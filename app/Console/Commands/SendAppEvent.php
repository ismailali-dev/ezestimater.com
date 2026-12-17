<?php

namespace App\Console\Commands;

use App\Jobs\SendAppEventWebhook;
use App\Models\User;
use App\Services\AppEventWebhook;
use Illuminate\Console\Command;

class SendAppEvent extends Command
{
    protected $signature = 'app-events:send
        {event : An event name, or "all" for one sample of each}
        {user_id? : User to build an app event from; omit for sample data}
        {--now : POST immediately instead of queueing}
        {--store=app_store : app_store (iOS) or google_play (Android), for sample data}
        {--renewal : Sample renewal; only with payment_succeeded}
        {--duplicate : Send each event twice with the same event_id (sends immediately)}';
    protected $description = 'Send sample events (email test@example.com) to the Make.com webhook, or re-send an app event';

    /** Shared by the samples of one run, so events about the same payment carry the same ids. */
    private string $run = '';

    public function handle(AppEventWebhook $webhook)
    {
        $name = $this->argument('event');
        if ($name !== 'all' && !in_array($name, AppEventWebhook::EVENTS, true)) {
            $this->error('Unknown event. Use "all" or one of: ' . implode(', ', AppEventWebhook::EVENTS));
            return 1;
        }

        if (!in_array($this->option('store'), ['app_store', 'google_play'], true)) {
            $this->error('--store must be app_store or google_play.');
            return 1;
        }
        if ($this->option('renewal') && $name !== 'payment_succeeded') {
            $this->error('--renewal only works with payment_succeeded.');
            return 1;
        }
        $this->run = now('UTC')->format('YmdHisv');

        $user = null;
        if ($this->argument('user_id')) {
            if (!in_array($name, AppEventWebhook::APP_EVENTS, true)) {
                $this->error('A user can only be given for: ' . implode(', ', AppEventWebhook::APP_EVENTS));
                return 1;
            }
            $user = User::find($this->argument('user_id'));
            if (!$user) {
                $this->error('User not found.');
                return 1;
            }
        }

        $failed = 0;
        foreach ($name === 'all' ? AppEventWebhook::EVENTS : [$name] as $event) {
            $payload = $user
                ? $webhook->basePayload($event, $user, 'manual_' . now()->format('YmdHis'))
                : $this->samplePayload($event);

            $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

            foreach ($this->option('duplicate') ? [false, true] : [false] as $again) {
                $label = $event . ($again ? ' again, same event_id' : '');
                $job = new SendAppEventWebhook($payload, false);
                if (!$this->option('now') && !$this->option('duplicate')) {
                    dispatch($job);
                    $this->info("Queued {$label}.");
                    continue;
                }

                try {
                    if (!config('services.make.webhook_url')) {
                        throw new \RuntimeException('MAKE_WEBHOOK_URL is not set.');
                    }
                    $job->handle();
                    $this->info("Sent {$label} (HTTP 200).");
                } catch (\Throwable $e) {
                    $this->error("{$label}: {$e->getMessage()}");
                    $failed++;
                }
            }
        }

        return $failed ? 1 : 0;
    }

    private function samplePayload(string $event): array
    {
        $now = now('UTC');
        $google = $this->option('store') === 'google_play';
        $renewal = (bool) $this->option('renewal');

        $payload = [
            'event' => $event,
            'event_id' => 'evt_test_' . $event . ($renewal ? '_renewal' : '') . '_' . $this->run,
            'occurred_at' => $now->format('Y-m-d\TH:i:s\Z'),
            'product' => AppEventWebhook::PRODUCT,
            'user_id' => 'test_0',
            'email' => 'test@example.com',
            'first_name' => 'Test',
            'last_name' => 'User',
            'company' => 'Test Builders',
            'platform' => $google ? 'android' : 'ios',
            'source' => 'website',
        ];

        $plan = [
            'plan' => $google ? 'ez_sub_plan_mon_03:ez-sub-plan-mon-03' : 'ez_sub_plan_mon_03',
            'plan_id' => '7',
            'plan_name' => 'AI Profit',
        ];

        if (!in_array($event, AppEventWebhook::BILLING_EVENTS, true)) {
            return $payload + [
                'phone' => '',
                'trial_months' => 3,
                'trial_start' => $now->toDateString(),
                'trial_end' => $now->copy()->addMonths(3)->toDateString(),
            ] + ($event === 'upgraded' ? ['plan' => 'AI Profit'] + $plan : ['plan' => 'free']);
        }

        $payload += $plan + [
            'billing_period' => 'monthly',
            'store' => $this->option('store'),
            // Fixed, so a renewal sent later belongs to the same subscription.
            'subscription_id' => 'test_subscription_' . $this->option('store'),
        ];

        // Google numbers renewals by adding "..0", "..1" to the first order id.
        $transaction = $google ? 'GPA.test-' . $this->run : 'test_txn_' . $this->run;
        if ($renewal) {
            $transaction .= $google ? '..0' : '_renewal';
        }

        if (in_array($event, ['subscription_started', 'payment_succeeded', 'payment_failed', 'refunded'], true)) {
            $payload += ['amount' => 49.00, 'currency' => 'USD'];
        }
        if (in_array($event, ['subscription_started', 'payment_succeeded', 'refunded'], true)) {
            $payload['transaction_id'] = $transaction;
        }
        if (in_array($event, ['subscription_started', 'payment_succeeded'], true)) {
            $payload['is_renewal'] = $renewal;
        }
        if ($event === 'payment_failed') {
            $payload['payment_attempt_id'] = 'test_attempt_' . $this->run;
        }
        if ($event === 'refunded') {
            $payload['refund_id'] = 'test_refund_' . $this->run;
        }
        if ($event === 'subscription_cancelled') {
            $payload['cancel_reason'] = 'unsubscribe';
        }

        return $payload;
    }
}

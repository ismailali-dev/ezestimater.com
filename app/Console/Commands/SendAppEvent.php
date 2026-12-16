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
        {--now : POST immediately instead of queueing}';
    protected $description = 'Send sample events (email test@example.com) to the Make.com webhook, or re-send an app event';

    public function handle(AppEventWebhook $webhook)
    {
        $name = $this->argument('event');
        if ($name !== 'all' && !in_array($name, AppEventWebhook::EVENTS, true)) {
            $this->error('Unknown event. Use "all" or one of: ' . implode(', ', AppEventWebhook::EVENTS));
            return 1;
        }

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

            $job = new SendAppEventWebhook($payload, false);
            if (!$this->option('now')) {
                dispatch($job);
                $this->info("Queued {$event}.");
                continue;
            }

            try {
                if (!config('services.make.webhook_url')) {
                    throw new \RuntimeException('MAKE_WEBHOOK_URL is not set.');
                }
                $job->handle();
                $this->info("Sent {$event} (HTTP 200).");
            } catch (\Throwable $e) {
                $this->error("{$event}: {$e->getMessage()}");
                $failed++;
            }
        }

        return $failed ? 1 : 0;
    }

    private function samplePayload(string $event): array
    {
        $now = now('UTC');
        $payload = [
            'event' => $event,
            'event_id' => 'evt_test_' . $event . '_' . $now->format('YmdHis'),
            'occurred_at' => $now->format('Y-m-d\TH:i:s\Z'),
            'product' => AppEventWebhook::PRODUCT,
            'user_id' => 'test_0',
            'email' => 'test@example.com',
            'first_name' => 'Test',
            'last_name' => 'User',
            'company' => 'Test Builders',
            'platform' => 'ios',
            'source' => 'website',
        ];

        if (!in_array($event, AppEventWebhook::BILLING_EVENTS, true)) {
            return $payload + [
                'phone' => '',
                'trial_months' => 3,
                'trial_start' => $now->toDateString(),
                'trial_end' => $now->copy()->addMonths(3)->toDateString(),
                'plan' => $event === 'upgraded' ? 'AI Profit' : 'free',
            ];
        }

        $payload += [
            'plan' => 'estimater_monthly',
            'billing_period' => 'monthly',
            'store' => 'app_store',
        ];

        if (in_array($event, ['subscription_started', 'payment_succeeded', 'payment_failed', 'refunded'], true)) {
            $payload += ['amount' => 49.00, 'currency' => 'USD', 'transaction_id' => 'test_' . $now->format('YmdHis')];
        }
        if (in_array($event, ['subscription_started', 'payment_succeeded'], true)) {
            $payload['is_renewal'] = false;
        }
        if ($event === 'subscription_cancelled') {
            $payload['cancel_reason'] = 'unsubscribe';
        }

        return $payload;
    }
}

<?php

namespace App\Console\Commands;

use App\Jobs\SendAppEventWebhook;
use App\Models\User;
use App\Services\AppEventWebhook;
use Illuminate\Console\Command;

class SendAppEvent extends Command
{
    protected $signature = 'app-events:send {event : signed_up|trial_started|trial_ending|upgraded} {user_id? : User to build the payload from; omit for sample data} {--now : POST immediately instead of queueing}';
    protected $description = 'Send (or re-send) one app event to the Make.com webhook; useful for testing';

    public function handle(AppEventWebhook $webhook)
    {
        $event = $this->argument('event');
        if (!in_array($event, AppEventWebhook::EVENTS, true)) {
            $this->error('Unknown event. Use one of: ' . implode(', ', AppEventWebhook::EVENTS));
            return 1;
        }

        if ($this->argument('user_id')) {
            $user = User::find($this->argument('user_id'));
            if (!$user) {
                $this->error('User not found.');
                return 1;
            }
            $payload = $webhook->basePayload($event, $user, 'manual_' . now()->format('YmdHis'));
        } else {
            $payload = [
                'event' => $event,
                'event_id' => 'evt_test_' . now()->format('YmdHis'),
                'occurred_at' => now('UTC')->format('Y-m-d\TH:i:s\Z'),
                'user_id' => 'test_0',
                'email' => 'test@example.com',
                'first_name' => 'Test',
                'last_name' => 'User',
                'company' => 'Test Builders',
                'phone' => '',
                'platform' => 'ios',
                'trial_months' => 3,
                'trial_start' => now()->toDateString(),
                'trial_end' => now()->addMonths(3)->toDateString(),
                'source' => 'website',
                'plan' => 'free',
            ];
        }

        $this->line(json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

        $job = new SendAppEventWebhook($payload, false);
        if ($this->option('now')) {
            $job->handle();
            $this->info('Sent (HTTP 200).');
        } else {
            dispatch($job);
            $this->info('Queued.');
        }

        return 0;
    }
}

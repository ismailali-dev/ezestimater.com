<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\AppEventWebhook;
use Illuminate\Console\Command;

class NotifyTrialEnding extends Command
{
    protected $signature = 'trials:notify-ending {--days=7 : Send when the trial ends within this many days} {--dry-run : List who would be notified without sending}';
    protected $description = 'Send the trial_ending app event for free trials ending within 7 days (once per user)';

    public function handle(AppEventWebhook $webhook)
    {
        $days = (int) $this->option('days');
        $now = now();

        $query = User::query()
            ->where('type', 'APP-USER')
            ->where('status', 1)
            ->where('trial_used', true)
            ->whereNull('trial_ending_notified_at')
            ->whereNotNull('trial_ends_at')
            ->where('trial_ends_at', '>', $now)
            ->where('trial_ends_at', '<=', $now->copy()->addDays($days))
            // Anyone already on a paid plan has upgraded; no reminder needed.
            ->whereDoesntHave('subscriptions', function ($q) {
                $q->where('is_active', 1)->where('amount', '>', 0)->where('status', 'active');
            })
            ->orderBy('id');

        if ($this->option('dry-run')) {
            foreach ($query->get(['id', 'email', 'trial_ends_at']) as $u) {
                $this->line("{$u->id}\t{$u->email}\t{$u->trial_ends_at}");
            }
            $this->info($query->count() . ' user(s) would be notified.');
            return 0;
        }

        $sent = 0;
        $query->chunkById(100, function ($users) use ($webhook, &$sent) {
            foreach ($users as $user) {
                $webhook->send('trial_ending', $user);
                $user->forceFill(['trial_ending_notified_at' => now()])->save();
                $sent++;
            }
        });

        $this->info("Queued trial_ending for {$sent} user(s).");
        return 0;
    }
}

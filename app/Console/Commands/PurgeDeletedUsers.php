<?php

namespace App\Console\Commands;

use App\Services\PurgeDeletedUser;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class PurgeDeletedUsers extends Command
{
    protected $signature = 'users:purge-deleted {--dry-run : Count eligible users without deleting anything}';
    protected $description = 'Anonymise accounts soft-deleted at least 30 days ago and remove their personal data; estimates and payment history are always kept';

    public function handle(PurgeDeletedUser $purger)
    {
        $cutoff = now()->subDays(30);
        $query = DB::table('users')->whereNotNull('deleted_at')->where('deleted_at', '<=', $cutoff)
            ->whereNotIn('id', DB::table('deleted_users')->select('user_id'));
        if ($this->option('dry-run')) {
            $this->info($query->count().' account(s) eligible for deletion.');
            return 0;
        }

        $deleted = 0;
        $failed = 0;
        $query->select('id')->orderBy('id')->chunkById(100, function ($users) use ($purger, $cutoff, &$deleted, &$failed) {
            foreach ($users as $user) {
                try {
                    $deleted += $purger->purge($user->id, $cutoff) ? 1 : 0;
                } catch (\Throwable $exception) {
                    $failed++;
                    report($exception);
                    $this->error('Could not purge user '.$user->id.'. See application logs.');
                }
            }
        });
        $this->info("Purged {$deleted} account(s); {$failed} failed.");
        return $failed ? 1 : 0;
    }
}

<?php

namespace App\Services;

use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class PurgeDeletedUser
{
    /**
     * Estimates are never deleted, whoever owned the account. They and the records they
     * reference (customers, codes, suppliers, product groups, templates, company) stay in
     * place, so the user row is kept as an anonymised tombstone instead of being removed.
     */
    public function purge(int $id, CarbonInterface $cutoff): bool
    {
        return DB::transaction(function () use ($id, $cutoff) {
            // Recheck under a lock so a restored or already purged account cannot be purged.
            $user = DB::table('users')->where('id', $id)->whereNotNull('deleted_at')
                ->where('deleted_at', '<=', $cutoff)
                ->whereNotIn('id', DB::table('deleted_users')->select('user_id'))
                ->lockForUpdate()->first();
            if (!$user) {
                return false;
            }

            if (!empty($user->trial_used) && Schema::hasTable('trial_identities')) {
                foreach (TrialEligibility::identities($user) as $kind => $hash) {
                    DB::table('trial_identities')->insertOrIgnore([
                        'kind' => $kind, 'identity_hash' => $hash,
                        'user_id' => $id, 'created_at' => now(),
                    ]);
                }
            }

            $files = [];
            foreach (['setting_documents' => ['file_path', 'public'],
                'takeoff_projects' => ['file_path', config('services.openai.takeoff_disk', 'local')],
                'user_invoice_settings' => ['logo', 'public']] as $table => [$column, $disk]) {
                if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
                    foreach (DB::table($table)->where('user_id', $id)->pluck($column) as $path) {
                        $files[] = [$disk, $path];
                    }
                }
            }
            $files[] = ['public', $user->sign ?? null];
            $files[] = ['public', $user->avatar ?? null];

            $projects = $this->ids('takeoff_projects', 'user_id', [$id]);
            $this->deleteWhere('takeoff_items', 'takeoff_project_id', $projects);

            // Retain subscriptions and contractor_transactions as payment history.
            // All queries include soft-deleted related records as well.
            foreach (['takeoff_projects', 'setting_documents', 'api_logs', 'openai_logs', 'ghl_event_logs',
                'template_user_syncs', 'user_addresses', 'user_settings', 'user_invoice_settings',
                'app_settings', 'user_module_permissions', 'stripe_accounts', 'user_roles', 'sessions'] as $table) {
                $this->deleteWhere($table, 'user_id', [$id]);
            }

            foreach (['personal_access_tokens' => 'tokenable', 'devices' => 'deviceable', 'notifications' => 'notifiable'] as $table => $prefix) {
                if (Schema::hasTable($table)) {
                    DB::table($table)->where($prefix.'_id', $id)
                        ->whereIn($prefix.'_type', array_unique([User::class, (new User)->getMorphClass()]))->delete();
                }
            }
            if (Schema::hasTable('password_resets')) {
                DB::table('password_resets')->where('email', $user->email)->delete();
            }

            DB::table('deleted_users')->insert([
                'user_id' => $id,
                'email' => $user->email,
                'deletion_requested_at' => $user->deleted_at,
                'deleted_at' => now(),
            ]);
            DB::table('users')->where('id', $id)->update($this->tombstone($id));

            // Keep database references on failure so the next run can retry storage cleanup.
            // Storage deletion is idempotent, but cannot be rolled back with SQL.
            foreach ($files as [$disk, $path]) {
                $this->deleteFile($disk, $path);
            }
            return true;
        });
    }

    /** Personal data wiped from the user row; estimates keep pointing at the id. */
    private function tombstone(int $id): array
    {
        $values = [
            'name' => 'Deleted User', 'first_name' => 'Deleted', 'last_name' => 'User',
            'email' => 'deleted-'.$id.'@deleted.invalid', 'temp_email' => null, 'phone' => '',
            'password' => bcrypt(Str::random(40)), 'raw_password' => null, 'remember_token' => null,
            'avatar' => 'users/default.png', 'sign' => null, 'settings' => null, 'device_token' => null,
            'verification_code' => null, 'verification_code_at' => null,
            'stripe_payment_id' => null, 'stripe_cust_id' => null, 'ezsubcontractor_user_id' => null,
            'trial_device_id' => null, 'updated_at' => now(),
        ];
        return array_intersect_key($values, array_flip(Schema::getColumnListing('users')));
    }

    private function deleteFile(string $disk, ?string $path): void
    {
        if (!$path || strpos($path, 'data:') === 0 || $path === 'users/default.png') {
            return;
        }
        // Only delete local storage keys, never arbitrary URLs or paths outside the disk.
        if (strpos($path, '://') !== false) {
            throw new \RuntimeException('Account file needs manual cleanup: external URL.');
        }
        $path = str_replace('\\', '/', $path);
        foreach (['storage/app/public/', 'storage/app/', 'storage/'] as $prefix) {
            if (strpos($path, $prefix) === 0) {
                $path = substr($path, strlen($prefix));
                break;
            }
        }
        if (strpos($path, '..') !== false || strpos($path, ':') !== false || substr($path, 0, 1) === '/') {
            throw new \RuntimeException('Account file has an unsafe storage path.');
        }
        $storage = Storage::disk($disk);
        if ($storage->exists($path) && !$storage->delete($path)) {
            throw new \RuntimeException('Could not remove account file.');
        }
    }

    private function ids(string $table, string $column, array $ids): array
    {
        return Schema::hasTable($table) && Schema::hasColumn($table, $column)
            ? DB::table($table)->whereIn($column, $ids)->pluck('id')->all() : [];
    }

    private function deleteWhere(string $table, string $column, array $ids): void
    {
        if (Schema::hasTable($table) && Schema::hasColumn($table, $column)) {
            DB::table($table)->whereIn($column, $ids)->delete();
        }
    }
}

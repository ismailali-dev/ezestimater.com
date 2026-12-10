<?php

namespace App\Console\Commands;

use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Creates an admin-panel login that can only see recently created users.
 * The role itself comes from the 2026_12_02_000001_create_new_users_viewer_role migration.
 */
class CreateNewUsersViewer extends Command
{
    protected $signature = 'admin:create-new-users-viewer
                            {email : Login email for the new account}
                            {--first-name=New : First name}
                            {--last-name=Users Viewer : Last name}
                            {--password= : Password (a random one is generated and printed when omitted)}';

    protected $description = 'Create an admin-panel login that can only view newly created users';

    public function handle(): int
    {
        $email = trim((string) $this->argument('email'));
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $this->error("\"{$email}\" is not a valid email address.");
            return self::FAILURE;
        }

        $roleName = User::NEW_USERS_VIEWER_ROLE;
        $role = DB::table('roles')->where('name', $roleName)->first();
        if (!$role) {
            $this->error("The \"{$roleName}\" role does not exist yet. Run: php artisan migrate");
            return self::FAILURE;
        }

        if (User::withTrashed()->where('email', $email)->exists()) {
            $this->error("A user with the email {$email} already exists.");
            return self::FAILURE;
        }

        $password = (string) $this->option('password');
        $generated = $password === '';
        if ($generated) {
            $password = Str::random(16);
        } elseif (strlen($password) < 8) {
            $this->error('The password must be at least 8 characters.');
            return self::FAILURE;
        }

        $first = (string) $this->option('first-name');
        $last = (string) $this->option('last-name');

        // Inserted directly so no model events fire (no sync, notification or CRM hooks for an admin login).
        // is_admin = 0 keeps this login out of the Contractors list, counts and exports.
        $id = DB::table('users')->insertGetId([
            'role_id' => $role->id,
            'name' => trim($first . ' ' . $last),
            'first_name' => $first,
            'last_name' => $last,
            'email' => $email,
            'email_verified_at' => now(),
            'password' => Hash::make($password),
            'type' => 'SUB-ADMIN',
            'phone' => '0000000000',
            'is_admin' => 0,
            'status' => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $days = (int) config('new_users_viewer.days', 7);
        $this->info("Created user #{$id}: {$email}");
        if ($generated) {
            $this->line("Password: {$password}");
        }
        $this->line("Sees only contractors created in the last {$days} days (set NEW_USERS_VIEWER_DAYS in .env to change).");
        $this->line('Log in at: ' . url(config('voyager.prefix', 'dashboard') . '/login'));

        return self::SUCCESS;
    }
}

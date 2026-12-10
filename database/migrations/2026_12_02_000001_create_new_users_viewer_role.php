<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the "New Users Viewer" admin role: it may log in to the admin panel and open the Contractors list,
 * nothing else. What it sees on that list (only recent sign-ups) and where it may go is enforced in code,
 * see config/new_users_viewer.php.
 *
 * Create a login for it with: php artisan admin:create-new-users-viewer <email>
 */
class CreateNewUsersViewerRole extends Migration
{
    private const ROLE = 'new_users_viewer';

    // browse_admin = open the panel, browse_users = open the Contractors list. Deliberately no read/edit/add/delete.
    private const PERMISSIONS = [
        'browse_admin' => null,
        'browse_users' => 'users',
    ];

    public function up()
    {
        if (!Schema::hasTable('roles') || !Schema::hasTable('permissions') || !Schema::hasTable('permission_role')) {
            return;
        }

        $role = DB::table('roles')->where('name', self::ROLE)->first();
        $roleId = $role
            ? (int) $role->id
            : (int) DB::table('roles')->insertGetId([
                'name' => self::ROLE,
                'display_name' => 'New Users Viewer',
                'created_at' => now(),
                'updated_at' => now(),
            ]);

        foreach (self::PERMISSIONS as $key => $table) {
            $permission = DB::table('permissions')->where('key', $key)->first();
            $permissionId = $permission
                ? (int) $permission->id
                : (int) DB::table('permissions')->insertGetId([
                    'key' => $key,
                    'table_name' => $table,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

            $linked = DB::table('permission_role')
                ->where('permission_id', $permissionId)
                ->where('role_id', $roleId)
                ->exists();
            if (!$linked) {
                DB::table('permission_role')->insert(['permission_id' => $permissionId, 'role_id' => $roleId]);
            }
        }
    }

    public function down()
    {
        if (!Schema::hasTable('roles')) {
            return;
        }

        $role = DB::table('roles')->where('name', self::ROLE)->first();
        if (!$role) {
            return;
        }

        // Never strand real logins on a role that no longer exists.
        if (DB::table('users')->where('role_id', $role->id)->exists()) {
            return;
        }

        DB::table('permission_role')->where('role_id', $role->id)->delete();
        DB::table('roles')->where('id', $role->id)->delete();
    }
}

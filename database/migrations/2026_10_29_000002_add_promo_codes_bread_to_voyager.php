<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Registers the "Promo Codes" admin section in Voyager (BREAD, menu entry and permissions),
 * so the section ships with the code instead of being clicked together on each server.
 */
class AddPromoCodesBreadToVoyager extends Migration
{
    public function up()
    {
        if (!Schema::hasTable('data_types') || !Schema::hasTable('data_rows')) {
            return;
        }

        $promoTypeId = $this->ensureDataType([
            'name' => 'promo_codes',
            'slug' => 'promo-codes',
            'display_name_singular' => 'Promo Code',
            'display_name_plural' => 'Promo Codes',
            'icon' => 'voyager-ticket',
            'model_name' => 'App\\Models\\PromoCode',
            'policy_name' => null,
            'controller' => 'App\\Http\\Controllers\\Admin\\PromoCodeController',
            'description' => 'Discount codes for membership plans',
            'generate_permissions' => 1,
            'server_side' => 0,
            'details' => json_encode([
                'order_column' => null,
                'order_display_column' => null,
                'order_direction' => 'desc',
                'default_search_key' => 'code',
                'scope' => null,
            ]),
        ]);

        $this->ensureRows($promoTypeId, [
            ['id', 'number', 'ID', 0, 1, 0, 0, 0, 0, 1, []],
            ['code', 'text', 'Promo Code', 1, 1, 1, 1, 1, 1, 2, [
                'description' => 'The code users type in the app. Saved in UPPERCASE and must be unique.',
            ]],
            ['name', 'text', 'Campaign Name', 1, 1, 1, 1, 1, 0, 3, [
                'description' => 'Internal label, e.g. "Black Friday 2026".',
            ]],
            ['description', 'text_area', 'Description', 0, 1, 1, 1, 1, 0, 4, []],
            ['discount_type', 'select_dropdown', 'Discount Type', 1, 1, 1, 1, 1, 1, 5, [
                'default' => 'percent',
                'options' => ['percent' => 'Percentage (%)', 'fixed' => 'Fixed amount ($)'],
            ]],
            ['discount_value', 'number', 'Discount Value', 1, 1, 1, 1, 1, 0, 6, [
                'default' => '0',
                'step' => '0.01',
                'min' => '0',
                'description' => 'Percent off (e.g. 20) or dollars off (e.g. 10.00) depending on the discount type. Leave 0 for a signup-only code.',
            ]],
            ['discount_duration', 'select_dropdown', 'Discount Applies To', 0, 1, 1, 1, 1, 1, 7, [
                'default' => 'once',
                'options' => [
                    'once' => 'First payment only',
                    'repeating' => 'A number of months (set below)',
                    'forever' => 'Every renewal',
                ],
            ]],
            ['discount_duration_months', 'number', 'Discount Months', 0, 1, 1, 1, 1, 0, 8, [
                'min' => '1',
                'description' => 'Only used when "Discount Applies To" is a number of months.',
            ]],
            ['promo_code_belongstomany_membership_relationship', 'relationship', 'Membership Plans', 1, 1, 1, 1, 1, 0, 9, [
                'model' => 'App\\Models\\Membership',
                'table' => 'memberships',
                'type' => 'belongsToMany',
                'column' => 'id',
                'key' => 'id',
                'label' => 'title',
                'pivot_table' => 'promo_code_membership',
                'pivot' => '1',
                'taggable' => '0',
                'description' => 'Select one or more plans. Leave empty to allow the code on every plan.',
            ]],
            ['renewable_types', 'select_multiple', 'Billing Duration', 1, 1, 1, 1, 1, 0, 10, [
                'options' => ['month' => 'Monthly', 'year' => 'Yearly'],
                'description' => 'Which plan durations the code works for. Leave empty for both.',
            ]],
            ['starts_at', 'timestamp', 'Valid From', 0, 1, 1, 1, 1, 0, 11, [
                'description' => 'Leave empty to start immediately.',
            ]],
            ['expires_at', 'timestamp', 'Valid Until', 1, 1, 1, 1, 1, 0, 12, [
                'description' => 'Leave empty for no expiry.',
            ]],
            // Hidden from the admin on request; NULL in the column means unlimited.
            ['max_redemptions', 'number', 'Max Total Uses', 0, 0, 0, 0, 0, 0, 13, [
                'min' => '1',
                'description' => 'Leave empty for unlimited.',
            ]],
            // Hidden from the admin on request; the column defaults to 1 (one use per contractor).
            ['max_redemptions_per_user', 'number', 'Max Uses Per User', 0, 0, 0, 0, 0, 0, 14, [
                'default' => '1',
                'min' => '1',
                'description' => 'Leave empty for unlimited.',
            ]],
            ['redemptions_count', 'number', 'Times Used', 1, 1, 0, 0, 0, 0, 15, []],
            ['is_active', 'radio_btn', 'Status', 1, 1, 1, 1, 1, 0, 16, [
                'default' => '1',
                'options' => ['1' => 'Active', '0' => 'Inactive'],
            ]],
            ['stripe_coupon_id', 'text', 'Stripe Coupon', 0, 1, 0, 0, 0, 0, 17, []],
            ['created_at', 'timestamp', 'Created At', 0, 1, 0, 0, 0, 0, 18, []],
            ['updated_at', 'timestamp', 'Updated At', 0, 0, 0, 0, 0, 0, 19, []],
        ]);

        $redemptionTypeId = $this->ensureDataType([
            'name' => 'promo_code_redemptions',
            'slug' => 'promo-code-redemptions',
            'display_name_singular' => 'Promo Code Use',
            'display_name_plural' => 'Promo Code Uses',
            'icon' => 'voyager-receipt',
            'model_name' => 'App\\Models\\PromoCodeRedemption',
            'policy_name' => null,
            'controller' => null,
            'description' => 'Who used which promo code on which plan',
            'generate_permissions' => 1,
            'server_side' => 0,
            'details' => json_encode([
                'order_column' => null,
                'order_display_column' => null,
                'order_direction' => 'desc',
                'default_search_key' => null,
                'scope' => null,
            ]),
        ]);

        $this->ensureRows($redemptionTypeId, [
            ['id', 'number', 'ID', 0, 1, 0, 0, 0, 0, 1, []],
            ['promo_code_id', 'number', 'Promo Code Id', 0, 0, 0, 0, 0, 0, 2, []],
            ['promo_code_redemption_belongsto_promo_code_relationship', 'relationship', 'Promo Code', 1, 1, 0, 0, 0, 0, 3, [
                'model' => 'App\\Models\\PromoCode',
                'table' => 'promo_codes',
                'type' => 'belongsTo',
                'column' => 'promo_code_id',
                'key' => 'id',
                'label' => 'code',
                'pivot_table' => 'promo_code_membership',
                'pivot' => '0',
                'taggable' => '0',
            ]],
            ['user_id', 'number', 'User Id', 0, 0, 0, 0, 0, 0, 4, []],
            ['promo_code_redemption_belongsto_user_relationship', 'relationship', 'Contractor', 1, 1, 0, 0, 0, 0, 5, [
                'model' => 'App\\Models\\User',
                'table' => 'users',
                'type' => 'belongsTo',
                'column' => 'user_id',
                'key' => 'id',
                'label' => 'email',
                'pivot_table' => 'promo_code_membership',
                'pivot' => '0',
                'taggable' => '0',
            ]],
            ['membership_id', 'number', 'Membership Id', 0, 0, 0, 0, 0, 0, 6, []],
            ['promo_code_redemption_belongsto_membership_relationship', 'relationship', 'Plan', 1, 1, 0, 0, 0, 0, 7, [
                'model' => 'App\\Models\\Membership',
                'table' => 'memberships',
                'type' => 'belongsTo',
                'column' => 'membership_id',
                'key' => 'id',
                'label' => 'title',
                'pivot_table' => 'promo_code_membership',
                'pivot' => '0',
                'taggable' => '0',
            ]],
            ['subscription_id', 'number', 'Subscription Id', 0, 1, 0, 0, 0, 0, 8, []],
            // Kept on the detail view only; hidden from the list on request.
            ['renewable_type', 'text', 'Duration', 0, 1, 0, 0, 0, 0, 9, []],
            ['platform', 'text', 'Platform', 0, 1, 0, 0, 0, 0, 10, []],
            ['original_amount', 'number', 'Plan Price', 0, 1, 0, 0, 0, 0, 11, []],
            ['discount_amount', 'number', 'Discount', 0, 1, 0, 0, 0, 0, 12, []],
            ['final_amount', 'number', 'Charged', 0, 1, 0, 0, 0, 0, 13, []],
            ['created_at', 'timestamp', 'Used At', 1, 1, 0, 0, 0, 0, 14, []],
            ['updated_at', 'timestamp', 'Updated At', 0, 0, 0, 0, 0, 0, 15, []],
        ]);

        // Show the promo code used on the existing Subscriptions screen.
        $subscriptionType = DB::table('data_types')->where('slug', 'subscriptions')->first();
        if ($subscriptionType) {
            $this->ensureRows($subscriptionType->id, [
                ['subscription_belongsto_promo_code_relationship', 'relationship', 'Promo Code', 1, 1, 0, 0, 0, 0, 12, [
                    'model' => 'App\\Models\\PromoCode',
                    'table' => 'promo_codes',
                    'type' => 'belongsTo',
                    'column' => 'promo_code_id',
                    'key' => 'id',
                    'label' => 'code',
                    'pivot_table' => 'promo_code_membership',
                    'pivot' => '0',
                    'taggable' => '0',
                ]],
                ['promo_code_id', 'number', 'Promo Code Id', 0, 0, 0, 0, 0, 0, 12, []],
                ['discount_amount', 'number', 'Discount', 0, 1, 0, 0, 0, 0, 13, []],
            ]);
        }

        // Permissions: admin gets everything, staff mirrors the Subscriptions screen (no delete).
        $this->ensurePermissions('promo_codes', ['browse', 'read', 'edit', 'add', 'delete'], [
            'admin' => ['browse', 'read', 'edit', 'add', 'delete'],
            'staff' => ['browse', 'read', 'edit', 'add'],
        ]);
        $this->ensurePermissions('promo_code_redemptions', ['browse', 'read', 'edit', 'add', 'delete'], [
            'admin' => ['browse', 'read', 'delete'],
            'staff' => ['browse', 'read'],
        ]);

        // Sidebar entries, right after "Subscriptions".
        $this->ensureMenuItems();
        Cache::forget('voyager_menu_admin');
    }

    public function down()
    {
        if (!Schema::hasTable('data_types')) {
            return;
        }

        foreach (['promo-codes', 'promo-code-redemptions'] as $slug) {
            $type = DB::table('data_types')->where('slug', $slug)->first();
            if ($type) {
                DB::table('data_rows')->where('data_type_id', $type->id)->delete();
                DB::table('data_types')->where('id', $type->id)->delete();
            }
        }

        $subscriptionType = DB::table('data_types')->where('slug', 'subscriptions')->first();
        if ($subscriptionType) {
            DB::table('data_rows')->where('data_type_id', $subscriptionType->id)
                ->whereIn('field', ['subscription_belongsto_promo_code_relationship', 'promo_code_id', 'discount_amount'])
                ->delete();
        }

        $permissionIds = DB::table('permissions')->whereIn('table_name', ['promo_codes', 'promo_code_redemptions'])->pluck('id');
        DB::table('permission_role')->whereIn('permission_id', $permissionIds)->delete();
        DB::table('permissions')->whereIn('id', $permissionIds)->delete();

        DB::table('menu_items')->whereIn('route', ['voyager.promo-codes.index', 'voyager.promo-code-redemptions.index'])->delete();
        DB::table('menu_items')->whereNull('parent_id')->where('title', 'Promo Codes')->whereNull('route')->delete();
        Cache::forget('voyager_menu_admin');
    }

    private function ensureDataType(array $attributes): int
    {
        $existing = DB::table('data_types')->where('slug', $attributes['slug'])->first();
        if ($existing) {
            return (int) $existing->id;
        }

        return (int) DB::table('data_types')->insertGetId(array_merge($attributes, [
            'created_at' => now(),
            'updated_at' => now(),
        ]));
    }

    /**
     * @param array<int, array{0:string,1:string,2:string,3:int,4:int,5:int,6:int,7:int,8:int,9:int,10:array}> $rows
     *   [field, type, display_name, browse, read, edit, add, delete, required, order, details]
     */
    private function ensureRows(int $dataTypeId, array $rows): void
    {
        foreach ($rows as $row) {
            [$field, $type, $displayName, $browse, $read, $edit, $add, $delete, $required, $order, $details] = $row;

            $exists = DB::table('data_rows')->where('data_type_id', $dataTypeId)->where('field', $field)->exists();
            if ($exists) {
                continue;
            }

            DB::table('data_rows')->insert([
                'data_type_id' => $dataTypeId,
                'field' => $field,
                'type' => $type,
                'display_name' => $displayName,
                'required' => $required,
                'browse' => $browse,
                'read' => $read,
                'edit' => $edit,
                'add' => $add,
                'delete' => $delete,
                'details' => json_encode($details ?: new \stdClass()),
                'order' => $order,
            ]);
        }
    }

    private function ensurePermissions(string $table, array $actions, array $roleGrants): void
    {
        $roles = DB::table('roles')->pluck('id', 'name');

        foreach ($actions as $action) {
            $key = "{$action}_{$table}";
            $permission = DB::table('permissions')->where('key', $key)->first();
            $permissionId = $permission
                ? (int) $permission->id
                : (int) DB::table('permissions')->insertGetId([
                    'key' => $key,
                    'table_name' => $table,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);

            foreach ($roleGrants as $roleName => $grantedActions) {
                if (!in_array($action, $grantedActions, true) || !isset($roles[$roleName])) {
                    continue;
                }
                $has = DB::table('permission_role')
                    ->where('permission_id', $permissionId)
                    ->where('role_id', $roles[$roleName])
                    ->exists();
                if (!$has) {
                    DB::table('permission_role')->insert([
                        'permission_id' => $permissionId,
                        'role_id' => $roles[$roleName],
                    ]);
                }
            }
        }
    }

    /**
     * Voyager renders a parent that has children as a dropdown toggle (its own link is never
     * opened), so the parent carries no route and the two screens are its children.
     */
    private function ensureMenuItems(): void
    {
        $menu = DB::table('menus')->where('name', 'admin')->first();
        if (!$menu) {
            return;
        }

        $parent = DB::table('menu_items')->where('menu_id', $menu->id)->whereNull('parent_id')
            ->where('title', 'Promo Codes')->first();
        if (!$parent) {
            $after = DB::table('menu_items')->where('menu_id', $menu->id)->where('route', 'voyager.subscriptions.index')->first();
            $order = $after ? (int) $after->order + 1 : (int) DB::table('menu_items')->where('menu_id', $menu->id)->whereNull('parent_id')->max('order') + 1;

            // Make room so the new entry sits directly under Subscriptions.
            DB::table('menu_items')->where('menu_id', $menu->id)->whereNull('parent_id')
                ->where('order', '>=', $order)->increment('order');

            $parentId = DB::table('menu_items')->insertGetId([
                'menu_id' => $menu->id,
                'title' => 'Promo Codes',
                'url' => '',
                'target' => '_self',
                'icon_class' => 'voyager-ticket',
                'color' => null,
                'parent_id' => null,
                'order' => $order,
                'route' => null,
                'parameters' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } else {
            $parentId = (int) $parent->id;
            // Repair an earlier version that put the list route on the parent itself.
            DB::table('menu_items')->where('id', $parentId)->update(['route' => null, 'url' => '']);
        }

        $children = [
            ['Manage Promo Codes', 'voyager.promo-codes.index', 'voyager-ticket', 1],
            ['Promo Code Uses', 'voyager.promo-code-redemptions.index', 'voyager-receipt', 2],
        ];
        foreach ($children as [$title, $route, $icon, $order]) {
            $exists = DB::table('menu_items')->where('menu_id', $menu->id)->where('route', $route)->exists();
            if ($exists) {
                continue;
            }
            DB::table('menu_items')->insert([
                'menu_id' => $menu->id,
                'title' => $title,
                'url' => '',
                'target' => '_self',
                'icon_class' => $icon,
                'color' => null,
                'parent_id' => $parentId,
                'order' => $order,
                'route' => $route,
                'parameters' => null,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }
}

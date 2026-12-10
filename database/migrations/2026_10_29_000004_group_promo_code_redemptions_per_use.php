<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Promo Code Uses" now holds ONE row per use (one contractor, one signup or checkout)
 * with the number of subscriptions it covered, instead of one row per plan.
 */
class GroupPromoCodeRedemptionsPerUse extends Migration
{
    public function up()
    {
        Schema::table('promo_code_redemptions', function (Blueprint $table) {
            $table->unsignedInteger('plans_count')->default(1)->after('subscription_id');
            $table->text('plans')->nullable()->after('plans_count');
        });

        $this->mergeExistingRows();
        $this->updateAdminColumns();
    }

    public function down()
    {
        $type = Schema::hasTable('data_types') ? DB::table('data_types')->where('slug', 'promo-code-redemptions')->first() : null;
        if ($type) {
            DB::table('data_rows')->where('data_type_id', $type->id)->whereIn('field', ['plans_count', 'plans'])->delete();
            DB::table('data_rows')->where('data_type_id', $type->id)
                ->where('field', 'promo_code_redemption_belongsto_membership_relationship')->update(['browse' => 1]);
        }

        Schema::table('promo_code_redemptions', function (Blueprint $table) {
            $table->dropColumn(['plans_count', 'plans']);
        });
    }

    /** Collapse per-plan rows written before this migration into one row per use. */
    private function mergeExistingRows(): void
    {
        $groups = DB::table('promo_code_redemptions')
            ->select('promo_code_id', 'user_id', 'platform', 'created_at')
            ->groupBy('promo_code_id', 'user_id', 'platform', 'created_at')
            ->get();

        $memberships = DB::table('memberships')->pluck('title', 'id');

        foreach ($groups as $group) {
            $rows = DB::table('promo_code_redemptions')
                ->where('promo_code_id', $group->promo_code_id)
                ->where('user_id', $group->user_id)
                ->where('platform', $group->platform)
                ->where('created_at', $group->created_at)
                ->orderBy('id')
                ->get();

            $keep = $rows->first();
            $titles = $rows->map(fn ($r) => $memberships[$r->membership_id] ?? null)->filter()->values();

            DB::table('promo_code_redemptions')->where('id', $keep->id)->update([
                'membership_id' => $rows->count() === 1 ? $keep->membership_id : null,
                'subscription_id' => $rows->count() === 1 ? $keep->subscription_id : null,
                'plans_count' => $rows->count(),
                'plans' => $titles->implode(', '),
                'original_amount' => $rows->sum('original_amount'),
                'discount_amount' => $rows->sum('discount_amount'),
                'final_amount' => $rows->sum('final_amount'),
            ]);

            DB::table('promo_code_redemptions')->whereIn('id', $rows->pluck('id')->reject($keep->id))->delete();
        }

        // "Times Used" now counts uses, not plans.
        foreach (DB::table('promo_codes')->pluck('id') as $promoId) {
            DB::table('promo_codes')->where('id', $promoId)->update([
                'redemptions_count' => DB::table('promo_code_redemptions')->where('promo_code_id', $promoId)->count(),
            ]);
        }
    }

    private function updateAdminColumns(): void
    {
        $type = Schema::hasTable('data_types') ? DB::table('data_types')->where('slug', 'promo-code-redemptions')->first() : null;
        if (!$type) {
            return;
        }

        // The per-plan column makes no sense on a grouped row; the plan names column replaces it.
        DB::table('data_rows')->where('data_type_id', $type->id)
            ->where('field', 'promo_code_redemption_belongsto_membership_relationship')
            ->update(['browse' => 0, 'read' => 0]);

        $rows = [
            ['plans_count', 'number', 'Subscriptions', 1, 1, 0, 0, 0, 0, 7, []],
            ['plans', 'text_area', 'Plans', 1, 1, 0, 0, 0, 0, 8, []],
        ];
        foreach ($rows as [$field, $fieldType, $displayName, $browse, $read, $edit, $add, $delete, $required, $order, $details]) {
            if (DB::table('data_rows')->where('data_type_id', $type->id)->where('field', $field)->exists()) {
                continue;
            }
            DB::table('data_rows')->insert([
                'data_type_id' => $type->id,
                'field' => $field,
                'type' => $fieldType,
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
}

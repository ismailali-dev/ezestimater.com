<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Promo codes can now be entered at signup (the "save password" step) to grant the
 * code's plans free for a number of months. This replaces the old "source=expo"
 * rule that gave 6 months instead of 3.
 */
class AddSignupAccessToPromoCodes extends Migration
{
    public function up()
    {
        Schema::table('promo_codes', function (Blueprint $table) {
            $table->unsignedSmallInteger('trial_months')->nullable()->after('discount_duration_months');
        });

        Schema::table('users', function (Blueprint $table) {
            $table->unsignedBigInteger('signup_promo_code_id')->nullable()->after('is_expo')->index();
        });

        // Admin form field, placed right after the discount settings.
        $type = Schema::hasTable('data_types') ? DB::table('data_types')->where('slug', 'promo-codes')->first() : null;
        if ($type && !DB::table('data_rows')->where('data_type_id', $type->id)->where('field', 'trial_months')->exists()) {
            DB::table('data_rows')->where('data_type_id', $type->id)->where('order', '>=', 9)->increment('order');
            DB::table('data_rows')->insert([
                'data_type_id' => $type->id,
                'field' => 'trial_months',
                'type' => 'number',
                'display_name' => 'Free Signup Access (months)',
                'required' => 0,
                'browse' => 1,
                'read' => 1,
                'edit' => 1,
                'add' => 1,
                'delete' => 1,
                'details' => json_encode([
                    'min' => '1',
                    'description' => 'If set, a new user can enter this code when creating their password and gets the selected plans free for this many months (instead of the standard 3-month trial on all plans). Leave empty for a purchase-discount-only code.',
                ]),
                'order' => 9,
            ]);
        }
    }

    public function down()
    {
        $type = Schema::hasTable('data_types') ? DB::table('data_types')->where('slug', 'promo-codes')->first() : null;
        if ($type) {
            DB::table('data_rows')->where('data_type_id', $type->id)->where('field', 'trial_months')->delete();
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('signup_promo_code_id');
        });
        Schema::table('promo_codes', function (Blueprint $table) {
            $table->dropColumn('trial_months');
        });
    }
}

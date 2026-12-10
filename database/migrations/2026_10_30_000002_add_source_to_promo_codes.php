<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A promo code now carries the lead source reported to the GHL webhook, so a
 * contractor who signs up with LAEXPO26 is tagged "expo", EZEMAIL26 "email",
 * EZCALL26 "cold_call". Signups without a sourced code are "website".
 */
class AddSourceToPromoCodes extends Migration
{
    private const SEED = ['LAEXPO26' => 'expo', 'EZEMAIL26' => 'email', 'EZCALL26' => 'cold_call'];

    public function up()
    {
        Schema::table('promo_codes', function (Blueprint $table) {
            $table->string('source', 32)->nullable()->after('trial_months');
        });

        foreach (self::SEED as $code => $source) {
            DB::table('promo_codes')->where('code', $code)->update(['source' => $source]);
        }

        // Admin form field, right after "Free Signup Access (months)".
        $type = Schema::hasTable('data_types') ? DB::table('data_types')->where('slug', 'promo-codes')->first() : null;
        if ($type && !DB::table('data_rows')->where('data_type_id', $type->id)->where('field', 'source')->exists()) {
            $after = DB::table('data_rows')->where('data_type_id', $type->id)->where('field', 'trial_months')->value('order') ?: 9;
            DB::table('data_rows')->where('data_type_id', $type->id)->where('order', '>', $after)->increment('order');
            DB::table('data_rows')->insert([
                'data_type_id' => $type->id,
                'field' => 'source',
                'type' => 'select_dropdown',
                'display_name' => 'Lead Source (GHL)',
                'required' => 0,
                'browse' => 1,
                'read' => 1,
                'edit' => 1,
                'add' => 1,
                'delete' => 1,
                'details' => json_encode([
                    'default' => '',
                    'options' => [
                        '' => 'Website (default)',
                        'expo' => 'Expo',
                        'email' => 'Email campaign',
                        'cold_call' => 'Cold call',
                    ],
                    'description' => 'Sent as "source" to the GoHighLevel webhook when a contractor signs up with this code. Leave on Website for ordinary codes.',
                ]),
                'order' => $after + 1,
            ]);
        }
    }

    public function down()
    {
        $type = Schema::hasTable('data_types') ? DB::table('data_types')->where('slug', 'promo-codes')->first() : null;
        if ($type) {
            DB::table('data_rows')->where('data_type_id', $type->id)->where('field', 'source')->delete();
        }

        Schema::table('promo_codes', function (Blueprint $table) {
            $table->dropColumn('source');
        });
    }
}

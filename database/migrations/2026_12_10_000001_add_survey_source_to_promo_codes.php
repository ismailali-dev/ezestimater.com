<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the "survey" lead source: contractors who sign up with EZSURVEY26 (the
 * survey results page that sends people to the app) are tagged "survey".
 *
 * EZSURVEY26 itself is created in the admin, not here. If it exists when this
 * runs, it is tagged "survey", and anyone who already signed up with it is moved
 * from "website" to "survey" so the weekly report counts them correctly.
 */
class AddSurveySourceToPromoCodes extends Migration
{
    private const CODE = 'EZSURVEY26';
    private const SOURCE = 'survey';

    public function up()
    {
        $this->setDropdownOption(true);

        $promoId = DB::table('promo_codes')->where('code', self::CODE)->value('id');
        if ($promoId) {
            DB::table('promo_codes')->where('id', $promoId)->update(['source' => self::SOURCE]);
            DB::table('users')
                ->where('signup_promo_code_id', $promoId)
                ->where('source', 'website')
                ->update(['source' => self::SOURCE]);
        }
    }

    public function down()
    {
        $this->setDropdownOption(false);

        $promoIds = DB::table('promo_codes')->where('source', self::SOURCE)->pluck('id');
        DB::table('users')->whereIn('signup_promo_code_id', $promoIds)->where('source', self::SOURCE)->update(['source' => 'website']);
        DB::table('promo_codes')->whereIn('id', $promoIds)->update(['source' => null]);
    }

    /** Adds or removes "Survey" in the admin form's Lead Source (GHL) dropdown. */
    private function setDropdownOption(bool $present)
    {
        $type = Schema::hasTable('data_types') ? DB::table('data_types')->where('slug', 'promo-codes')->first() : null;
        $row = $type ? DB::table('data_rows')->where('data_type_id', $type->id)->where('field', 'source')->first() : null;
        if (!$row) {
            return;
        }

        $details = json_decode($row->details, true) ?: [];
        $options = $details['options'] ?? [];
        if ($present) {
            $options[self::SOURCE] = 'Survey';
        } else {
            unset($options[self::SOURCE]);
        }
        $details['options'] = $options;

        DB::table('data_rows')->where('id', $row->id)->update([
            'details' => json_encode($details),
        ]);
    }
}

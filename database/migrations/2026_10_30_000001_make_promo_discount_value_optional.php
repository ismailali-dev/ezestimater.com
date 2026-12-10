<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * "Discount Value" on the promo code form is optional and pre-filled with 0,
 * so a signup-only code can be saved without typing anything there.
 */
class MakePromoDiscountValueOptional extends Migration
{
    public function up()
    {
        $this->setRequired(0, '0');
    }

    public function down()
    {
        $this->setRequired(1, null);
    }

    private function setRequired(int $required, ?string $default): void
    {
        $type = Schema::hasTable('data_types') ? DB::table('data_types')->where('slug', 'promo-codes')->first() : null;
        if (!$type) {
            return;
        }

        $row = DB::table('data_rows')->where('data_type_id', $type->id)->where('field', 'discount_value')->first();
        if (!$row) {
            return;
        }

        $details = json_decode($row->details, true) ?: [];
        if ($default === null) {
            unset($details['default']);
        } else {
            $details['default'] = $default;
        }
        $details['description'] = 'Percent off (e.g. 20) or dollars off (e.g. 10.00) depending on the discount type. Leave 0 for a signup-only code.';

        DB::table('data_rows')->where('id', $row->id)->update([
            'required' => $required,
            'details' => json_encode($details),
        ]);
    }
}

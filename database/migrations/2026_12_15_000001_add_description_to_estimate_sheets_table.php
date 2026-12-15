<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up()
    {
        Schema::table('estimate_sheets', function (Blueprint $table) {
            // Per-estimate override of the line description. NULL = use the code's description.
            $table->text('description')->nullable()->after('unit');
        });
    }

    public function down()
    {
        Schema::table('estimate_sheets', function (Blueprint $table) {
            $table->dropColumn('description');
        });
    }
};

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('template_user_syncs', function (Blueprint $table) {
            $table->unsignedBigInteger('cloned_template_id')->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('template_user_syncs', function (Blueprint $table) {
            $table->dropColumn('cloned_template_id');
        });
    }
};

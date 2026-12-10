<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class AddAppEventFieldsToUsersTable extends Migration
{
    public function up()
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('trial_started_at')->nullable()->after('trial_ends_at');
            $table->timestamp('trial_ending_notified_at')->nullable()->after('trial_started_at');
        });

        // Existing trials: derive the start from the end minus the trial length.
        DB::table('users')->where('trial_used', true)->whereNotNull('trial_ends_at')->where('is_expo', true)
            ->update(['trial_started_at' => DB::raw('DATE_SUB(trial_ends_at, INTERVAL 6 MONTH)')]);
        DB::table('users')->where('trial_used', true)->whereNotNull('trial_ends_at')->where('is_expo', false)
            ->update(['trial_started_at' => DB::raw('DATE_SUB(trial_ends_at, INTERVAL 3 MONTH)')]);
    }

    public function down()
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['trial_started_at', 'trial_ending_notified_at']);
        });
    }
}

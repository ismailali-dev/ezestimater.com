<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Multi-pass takeoff: notes about where the AI passes disagreed and what the
 * consensus merge changed, kept apart from the validation warnings.
 */
class AddConsensusNotesToTakeoffProjectsTable extends Migration
{
    public function up()
    {
        Schema::table('takeoff_projects', function (Blueprint $table) {
            if (!Schema::hasColumn('takeoff_projects', 'consensus_notes')) {
                $table->json('consensus_notes')->nullable()->after('warnings');
            }
        });
    }

    public function down()
    {
        Schema::table('takeoff_projects', function (Blueprint $table) {
            $table->dropColumn(['consensus_notes']);
        });
    }
}

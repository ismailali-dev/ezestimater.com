<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Geometry-first takeoff: per-item derivation / assumption flag and per-project
 * geometry, sheet conflicts and sanity-check warnings.
 */
class AddGeometryFieldsToTakeoffTables extends Migration
{
    public function up()
    {
        Schema::table('takeoff_items', function (Blueprint $table) {
            if (!Schema::hasColumn('takeoff_items', 'derivation')) {
                $table->string('derivation', 500)->nullable()->after('unit');
            }
            if (!Schema::hasColumn('takeoff_items', 'is_assumption')) {
                $table->boolean('is_assumption')->default(false)->after('derivation');
            }
        });

        Schema::table('takeoff_projects', function (Blueprint $table) {
            if (!Schema::hasColumn('takeoff_projects', 'geometry')) {
                $table->json('geometry')->nullable()->after('project_info');
            }
            if (!Schema::hasColumn('takeoff_projects', 'conflicts')) {
                $table->json('conflicts')->nullable()->after('geometry');
            }
            if (!Schema::hasColumn('takeoff_projects', 'warnings')) {
                $table->json('warnings')->nullable()->after('conflicts');
            }
        });
    }

    public function down()
    {
        Schema::table('takeoff_items', function (Blueprint $table) {
            $table->dropColumn(['derivation', 'is_assumption']);
        });

        Schema::table('takeoff_projects', function (Blueprint $table) {
            $table->dropColumn(['geometry', 'conflicts', 'warnings']);
        });
    }
}

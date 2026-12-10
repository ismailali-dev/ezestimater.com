<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateTakeoffItemsTable extends Migration
{
    public function up()
    {
        Schema::create('takeoff_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('takeoff_project_id');
            $table->string('trade', 100)->nullable();
            $table->string('category', 150)->nullable();
            $table->string('description', 500);
            // count | length | area | volume | lump_sum
            $table->string('measurement_type', 20)->default('count');
            $table->decimal('quantity', 12, 2)->default(0);
            $table->string('unit', 30)->nullable();
            $table->decimal('confidence', 4, 3)->nullable();
            $table->unsignedInteger('page_number')->nullable();
            $table->text('source_note')->nullable();
            $table->decimal('suggested_labor_cost', 12, 2)->nullable();
            $table->decimal('suggested_material_cost', 12, 2)->nullable();
            $table->string('suggested_product_group', 150)->nullable();
            $table->string('suggested_code_name', 150)->nullable();
            $table->unsignedBigInteger('code_id')->nullable();
            // ai | exact | fuzzy | manual | generated
            $table->string('match_method', 30)->nullable();
            $table->boolean('code_generated')->default(false);
            // pending | approved | rejected | transferred
            $table->string('status', 20)->default('pending');
            // ai | manual
            $table->string('source', 20)->default('ai');
            $table->unsignedBigInteger('estimate_sheet_id')->nullable();
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->timestamp('transferred_at')->nullable();
            $table->timestamps();

            $table->foreign('takeoff_project_id')->references('id')->on('takeoff_projects')->onDelete('cascade');
            $table->index(['takeoff_project_id', 'status']);
        });
    }

    public function down()
    {
        Schema::dropIfExists('takeoff_items');
    }
}

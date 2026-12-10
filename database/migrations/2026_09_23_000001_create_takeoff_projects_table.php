<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateTakeoffProjectsTable extends Migration
{
    public function up()
    {
        Schema::create('takeoff_projects', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id');
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('estimate_id')->nullable();
            $table->string('name');
            $table->string('provider', 50)->default('openai');
            $table->string('model', 100)->nullable();
            $table->string('original_name');
            $table->string('file_path');
            $table->string('mime_type', 100)->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('checksum', 64)->nullable();
            $table->unsignedInteger('page_count')->nullable();
            // uploaded | processing | review | completed | failed
            $table->string('status', 30)->default('uploaded');
            $table->unsignedTinyInteger('progress')->default(0);
            $table->text('error_message')->nullable();
            $table->text('summary')->nullable();
            $table->json('project_info')->nullable();
            $table->json('provider_response')->nullable();
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->timestamp('submitted_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamp('transferred_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->index(['company_id', 'status']);
            $table->index('estimate_id');
        });
    }

    public function down()
    {
        Schema::dropIfExists('takeoff_projects');
    }
}

<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateOpenaiLogsTable extends Migration
{
    public function up()
    {
        Schema::create('openai_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->unsignedBigInteger('company_id')->nullable()->index();
            $table->unsignedBigInteger('takeoff_project_id')->nullable()->index();
            $table->string('endpoint', 190);
            $table->string('model', 100)->nullable();
            $table->string('file_name', 255)->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->longText('request_body')->nullable();   // payload sent (PDF bytes replaced by a marker)
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->longText('response_body')->nullable();  // raw OpenAI JSON
            $table->unsignedInteger('prompt_tokens')->default(0);
            $table->unsignedInteger('completion_tokens')->default(0);
            $table->unsignedInteger('duration_ms')->default(0);
            $table->boolean('success')->default(false);
            $table->text('error_message')->nullable();
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down()
    {
        Schema::dropIfExists('openai_logs');
    }
}

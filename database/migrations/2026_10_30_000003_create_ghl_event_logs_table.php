<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per attempt to POST an app event (signed_up, trial_started, trial_ending,
 * upgraded) to the Make.com -> GoHighLevel webhook: the payload sent and what came back.
 */
class CreateGhlEventLogsTable extends Migration
{
    public function up()
    {
        Schema::create('ghl_event_logs', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('event', 50)->index();
            $table->string('event_id', 190)->index();
            $table->unsignedSmallInteger('attempt')->default(1);
            $table->string('url', 500)->nullable();
            $table->longText('request_payload')->nullable();   // JSON body sent to the webhook
            $table->unsignedSmallInteger('status_code')->nullable();
            $table->longText('response_body')->nullable();     // raw body returned by the webhook
            $table->json('response_headers')->nullable();
            $table->unsignedInteger('duration_ms')->default(0);
            $table->boolean('success')->default(false)->index();
            $table->text('error_message')->nullable();          // connection error or rejection reason
            $table->timestamp('created_at')->nullable()->index();
        });
    }

    public function down()
    {
        Schema::dropIfExists('ghl_event_logs');
    }
}

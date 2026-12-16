<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per billing event already queued for the marketing webhook. The unique event_id
 * means a re-delivered store or Stripe notification is not sent a second time.
 */
return new class extends Migration
{
    public function up()
    {
        Schema::create('billing_event_claims', function (Blueprint $table) {
            $table->id();
            $table->string('event_id', 190)->unique();
            $table->string('event', 50);
            $table->unsignedBigInteger('user_id')->nullable()->index();
            $table->string('transaction_id', 190)->nullable()->index();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down()
    {
        Schema::dropIfExists('billing_event_claims');
    }
};

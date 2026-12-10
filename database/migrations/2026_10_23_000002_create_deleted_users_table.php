<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreateDeletedUsersTable extends Migration
{
    public function up()
    {
        Schema::create('deleted_users', function (Blueprint $table) {
            $table->id();
            // Deliberately no foreign key: this record survives the user.
            $table->unsignedBigInteger('user_id')->unique();
            $table->string('email');
            $table->timestamp('deletion_requested_at');
            $table->timestamp('deleted_at');
        });
    }

    public function down()
    {
        Schema::dropIfExists('deleted_users');
    }
}

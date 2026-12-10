<?php

use App\Services\TrialEligibility;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class CreateTrialIdentitiesTable extends Migration
{
    public function up()
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('trial_device_id', 128)->nullable();
        });
        Schema::create('trial_identities', function (Blueprint $table) {
            $table->id();
            $table->string('kind', 16);
            $table->string('identity_hash', 64);
            // No foreign key: trial history must survive permanent account deletion.
            $table->unsignedBigInteger('user_id')->index();
            $table->timestamp('created_at');
            $table->unique(['kind', 'identity_hash']);
        });

        DB::table('users')->where('trial_used', true)->orderBy('id')->chunkById(500, function ($users) {
            foreach ($users as $user) {
                $this->remember($user, $user->id);
            }
        });
        DB::table('deleted_users')->orderBy('id')->chunkById(500, function ($users) {
            foreach ($users as $user) {
                $this->remember($user, $user->user_id);
            }
        });
    }

    private function remember($user, $id): void
    {
        foreach (TrialEligibility::identities($user) as $kind => $hash) {
            DB::table('trial_identities')->insertOrIgnore([
                'kind' => $kind, 'identity_hash' => $hash, 'user_id' => $id, 'created_at' => now(),
            ]);
        }
    }

    public function down()
    {
        Schema::dropIfExists('trial_identities');
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('trial_device_id');
        });
    }
}

<?php

namespace App\Jobs;

use App\Models\User;
use App\Notifications\FirebasePushNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Sends the "Get Started" welcome push after signup.
 *
 * At the moment save_password runs, the app has not yet called /device-token-update
 * (it needs the auth token that save_password returns), so the user has no device.
 * FirebasePushNotification::via() is evaluated when notify() is called, which means the
 * push channel would be skipped forever. This job re-checks for a device token on each
 * attempt and only sends once one exists. On the final attempt it falls back to the
 * database notification only, so the in-app list still shows the message.
 */
class SendWelcomePushNotification implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /** Re-check for a device token this many times. */
    public int $tries = 10;

    /** Seconds to wait between re-checks. */
    public int $retryAfterSeconds = 30;

    public function __construct(
        public int $userId,
        public string $title,
        public string $body
    ) {
    }

    public function handle(): void
    {
        $user = User::find($this->userId);

        if (!$user) {
            return;
        }

        $hasDevice = $user->devices()
            ->whereNotNull('device_token')
            ->where('device_token', '!=', '')
            ->exists();

        if (!$hasDevice && $this->attempts() < $this->tries) {
            Log::info('Welcome push: no device token yet, retrying', [
                'user_id' => $user->id,
                'attempt' => $this->attempts(),
            ]);
            $this->release($this->retryAfterSeconds);
            return;
        }

        // via() picks the Firebase channel when a device exists, database only otherwise.
        $user->notifyNow(new FirebasePushNotification($this->title, $this->body));
    }
}

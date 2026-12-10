<?php

namespace App\Console\Commands;

use App\Jobs\SendAppEventWebhook;
use App\Models\PromoCode;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Queue;

/**
 * Runs the real onboarding API flow (register -> email -> verify -> save password) for a
 * throw-away test account, optionally with a promo code, and shows the marketing webhook
 * payloads. With --send-webhook the trial_started/signed_up events are POSTed to the
 * configured Make.com URL (which feeds GHL) so the integration can be checked end to end.
 */
class TestSignupFlow extends Command
{
    protected $signature = 'signup:test-flow
        {--email= : Email for the test account (default: promo-test+<time>@example.com)}
        {--promo= : Promo code to apply at the save-password step}
        {--source=website : Value sent as "source"}
        {--send-webhook : Actually POST the signed_up and trial_started events to MAKE_WEBHOOK_URL}
        {--cleanup : Delete the test account and everything it created when done}';

    protected $description = 'Run the signup flow for a test account (optionally with a promo code) and send the GHL webhook';

    public function handle(Kernel $kernel): int
    {
        $email = $this->option('email') ?: 'promo-test+' . now()->format('YmdHis') . '@example.com';
        $promo = trim((string) $this->option('promo'));
        $phone = '555' . random_int(1000000, 9999999);

        if ($promo !== '' && !PromoCode::findByCode($promo)) {
            $this->warn("Promo code '{$promo}' does not exist in the admin; the save-password step should reject it.");
        }

        // Keep the test self-contained: no emails/pushes go out and queued jobs are captured here.
        Mail::fake();
        Notification::fake();
        Queue::fake();

        $this->info("1. Register ({$phone})");
        $r = $this->call_($kernel, '/api/on-boarding/user-registration', [
            'first_name' => 'Promo', 'last_name' => 'Tester', 'phone' => $phone,
            'company_name' => 'Promo Test Builders', 'company_address' => '1 Test Street',
            'city' => 'Austin', 'state_id' => (int) DB::table('states')->value('id') ?: 1, 'zip_code' => '73301', 'position' => 'Owner',
        ]);
        if (empty($r['status'])) {
            return $this->fail_('registration', $r);
        }
        $userId = (int) $r['data']['user']['user_id'];
        $this->line("   user_id={$userId}");

        $this->info("2. Email ({$email})");
        $r = $this->call_($kernel, '/api/on-boarding/user-email-verification', ['user_id' => $userId, 'email' => $email]);
        if (empty($r['status'])) {
            return $this->fail_('email step', $r, $userId);
        }
        $code = User::find($userId)->verification_code;
        $this->line("   verification code (read from DB, email is faked): {$code}");

        $this->info('3. Verify code');
        $r = $this->call_($kernel, '/api/on-boarding/user-email-code-verification', ['user_id' => $userId, 'verification_code' => $code]);
        if (empty($r['status'])) {
            return $this->fail_('verification', $r, $userId);
        }

        $this->info('4. Save password' . ($promo !== '' ? " with promo code {$promo}" : ' (no promo code)'));
        $r = $this->call_($kernel, '/api/on-boarding/user-password-save', [
            'user_id' => $userId, 'password' => 'Passw0rd!x', 'confirmed' => 'Passw0rd!x',
            'source' => $this->option('source'), 'promo_code' => $promo,
        ]);
        $this->line('   response: ' . json_encode(array_diff_key($r, ['token' => 1]), JSON_UNESCAPED_SLASHES));
        if (empty($r['status'])) {
            return $this->fail_('save password', $r, $userId);
        }

        $user = User::find($userId);
        $this->info('5. Result');
        $this->table(['plan', 'ends_at', 'promo_code_id', 'amount'], $user->subscriptions()->get()->map(fn ($s) => [
            $s->slug, optional($s->ends_at)->toDateString(), $s->promo_code_id, $s->getRawOriginal('amount'),
        ])->all());
        $this->line("   trial: {$user->trial_started_at} -> {$user->trial_ends_at} | is_expo=" . var_export((bool) $user->is_expo, true)
            . " | signup_promo_code_id=" . var_export($user->signup_promo_code_id, true));

        $this->info('6. Webhook events queued for Make.com / GHL');
        $jobs = collect(Queue::pushedJobs()[SendAppEventWebhook::class] ?? [])->pluck('job')
            ->filter(fn (SendAppEventWebhook $job) => $job->payload['user_id'] === (string) $userId);
        foreach ($jobs as $job) {
            $this->line(json_encode($job->payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        }

        if ($this->option('send-webhook')) {
            $url = config('services.make.webhook_url');
            if (!$url) {
                $this->error('MAKE_WEBHOOK_URL is not set; nothing sent.');
            } else {
                $this->info("7. Sending to {$url}");
                foreach ($jobs as $job) {
                    $payload = $job->payload;
                    $payload['platform'] = $payload['platform'] === 'unknown' ? 'android' : $payload['platform'];
                    try {
                        (new SendAppEventWebhook($payload, false))->handle();
                        $this->line("   sent {$payload['event']} ({$payload['event_id']}) -> HTTP 200");
                    } catch (\Throwable $e) {
                        $this->error("   {$payload['event']} failed: " . $e->getMessage());
                    }
                }
            }
        } else {
            $this->comment('   (not sent; add --send-webhook to POST these to Make.com / GHL)');
        }

        if ($this->option('cleanup')) {
            $this->cleanup($userId);
            $this->info("Cleaned up test account {$userId}.");
        } else {
            $this->comment("Test account {$userId} ({$email}) kept. Re-run with --cleanup to remove it, or delete it from the admin.");
        }

        return 0;
    }

    private function call_(Kernel $kernel, string $path, array $params): array
    {
        $request = Request::create($path, 'POST', $params, [], [], ['HTTP_ACCEPT' => 'application/json']);
        $response = $kernel->handle($request);
        $json = json_decode($response->getContent(), true);

        return is_array($json) ? $json : ['status' => false, 'message' => 'HTTP ' . $response->getStatusCode() . ' ' . substr(strip_tags($response->getContent()), 0, 200)];
    }

    private function fail_(string $step, array $response, ?int $userId = null): int
    {
        $this->error("Stopped at {$step}: " . ($response['message'] ?? json_encode($response)));
        if ($userId && $this->option('cleanup')) {
            $this->cleanup($userId);
        }

        return 1;
    }

    private function cleanup(int $userId): void
    {
        DB::transaction(function () use ($userId) {
            $user = User::find($userId);
            if (!$user) {
                return;
            }
            foreach (DB::table('promo_code_redemptions')->where('user_id', $userId)->get() as $redemption) {
                DB::table('promo_codes')->where('id', $redemption->promo_code_id)->where('redemptions_count', '>', 0)->decrement('redemptions_count');
            }
            DB::table('promo_code_redemptions')->where('user_id', $userId)->delete();
            DB::table('subscriptions')->where('user_id', $userId)->delete();
            DB::table('trial_identities')->where('user_id', $userId)->delete();
            DB::table('personal_access_tokens')->where('tokenable_id', $userId)->where('tokenable_type', User::class)->delete();
            $user->settings()->delete();
            $user->userAddress()->delete();
            $user->company()->delete();
            $user->forceDelete();
        });
    }
}

<?php

namespace App\Jobs;

use App\Models\GhlEventLog;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * POSTs one app lifecycle event to the Make.com webhook (which feeds GoHighLevel).
 *
 * The receiver treats anything other than a 200 as "not received", so the job
 * throws on a failed response and lets the queue retry with backoff. event_id is
 * deterministic, so a retry can never create a duplicate on their side.
 *
 * Every attempt (payload sent + response received) is recorded in ghl_event_logs.
 */
class SendAppEventWebhook implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 6;

    /** Seconds between attempts: 1 min, 5 min, 15 min, 1 h, 3 h. */
    public array $backoff = [60, 300, 900, 3600, 10800];

    /** Attempts to wait for the app to register a device before sending platform=unknown. */
    private const PLATFORM_WAIT_ATTEMPTS = 3;

    public function __construct(public array $payload, public bool $resolvePlatform = false)
    {
    }

    public function handle(): void
    {
        $url = config('services.make.webhook_url');
        if (!$url) {
            Log::warning('App event webhook skipped: MAKE_WEBHOOK_URL is not set', ['event_id' => $this->payload['event_id'] ?? null]);
            return;
        }

        if ($this->resolvePlatform && ($this->payload['platform'] ?? 'unknown') === 'unknown') {
            $platform = self::platformForUser((int) $this->payload['user_id']);
            if ($platform === 'unknown' && $this->attempts() < self::PLATFORM_WAIT_ATTEMPTS) {
                // The app registers its device only after signup returns the auth token.
                $this->release(30);
                return;
            }
            $this->payload['platform'] = $platform;
        }

        $startedAt = microtime(true);

        $header = config('services.make.key_header');
        $key = config('services.make.key');

        try {
            $response = Http::timeout((int) config('services.make.timeout', 15))
                ->acceptJson()
                ->withHeaders($header && $key ? [$header => $key] : [])
                ->post($url, $this->payload);
        } catch (\Throwable $e) {
            // No HTTP response at all (DNS, timeout, TLS...). Record it, then let the queue retry.
            $this->logAttempt($url, null, $startedAt, $e->getMessage());
            throw $e;
        }

        $rejected = $response->status() !== 200
            ? sprintf('Rejected with HTTP %d: %s', $response->status(), substr($response->body(), 0, 200))
            : null;

        $this->logAttempt($url, $response, $startedAt, $rejected);

        if ($rejected) {
            throw new \RuntimeException(sprintf('App event webhook %s %s', $this->payload['event_id'] ?? '?', lcfirst($rejected)));
        }

        Log::info('App event webhook sent', ['event' => $this->payload['event'] ?? null, 'event_id' => $this->payload['event_id'] ?? null]);
    }

    /**
     * Store what was sent to GHL and what came back. Logging must never break the send
     * itself, so any DB problem here is reported to the log file and swallowed.
     */
    private function logAttempt(string $url, ?Response $response, float $startedAt, ?string $error): void
    {
        try {
            GhlEventLog::create([
                'user_id' => isset($this->payload['user_id']) ? (int) $this->payload['user_id'] : null,
                'event' => (string) ($this->payload['event'] ?? ''),
                'event_id' => (string) ($this->payload['event_id'] ?? ''),
                'attempt' => max(1, (int) $this->attempts()),
                'url' => substr($url, 0, 500),
                'request_payload' => json_encode($this->payload),
                'status_code' => $response ? $response->status() : null,
                'response_body' => $response ? $response->body() : null,
                'response_headers' => $response ? $response->headers() : null,
                'duration_ms' => (int) round((microtime(true) - $startedAt) * 1000),
                'success' => $response !== null && $error === null,
                'error_message' => $error ? substr($error, 0, 2000) : null,
                'created_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::error('Could not write ghl_event_logs row', ['event_id' => $this->payload['event_id'] ?? null, 'error' => $e->getMessage()]);
        }
    }

    /** ios / android from the user's most recently used device, or unknown. */
    public static function platformForUser(int $userId): string
    {
        $user = User::find($userId);
        $type = $user ? $user->devices()->orderByDesc('updated_at')->value('device_type') : null;

        return in_array($type, ['ios', 'android'], true) ? $type : 'unknown';
    }
}

<?php

namespace App\Services;

use App\Jobs\SendAppEventWebhook;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Builds the payload agreed with marketing for the Make.com app-events webhook
 * and queues it (Event Webhook Spec v1).
 *
 * App events:     signed_up, trial_started, trial_ending, upgraded.
 * Billing events: subscription_started, payment_succeeded, payment_failed,
 *                 subscription_cancelled, subscription_expired, refunded.
 */
class AppEventWebhook
{
    public const PRODUCT = 'ez_estimater';

    public const APP_EVENTS = ['signed_up', 'trial_started', 'trial_ending', 'upgraded'];

    public const BILLING_EVENTS = [
        'subscription_started', 'payment_succeeded', 'payment_failed',
        'subscription_cancelled', 'subscription_expired', 'refunded',
    ];

    public const EVENTS = [
        'signed_up', 'trial_started', 'trial_ending', 'upgraded',
        'subscription_started', 'payment_succeeded', 'payment_failed',
        'subscription_cancelled', 'subscription_expired', 'refunded',
    ];

    /**
     * @param array       $overrides   Fields to force, e.g. ['platform' => 'ios', 'plan' => 'AI Profit'].
     * @param string|null $idSuffix    Extra uniqueness for event_id (e.g. a store transaction id for upgrades).
     * @param bool        $afterCommit Dispatch only once the surrounding DB transaction commits.
     */
    public function send(string $event, User $user, array $overrides = [], ?string $idSuffix = null, bool $afterCommit = false): array
    {
        if (!in_array($event, self::APP_EVENTS, true)) {
            throw new \InvalidArgumentException("Unknown app event: {$event}");
        }

        $payload = array_merge($this->basePayload($event, $user, $idSuffix), $overrides);

        // Signup-time events fire before the app has registered a device, so let the job look it up.
        $resolvePlatform = ($payload['platform'] ?? 'unknown') === 'unknown';

        $job = new SendAppEventWebhook($payload, $resolvePlatform);
        if ($resolvePlatform) {
            $job->delay(now()->addSeconds(20));
        }
        if ($afterCommit) {
            $job->afterCommit();
        }
        dispatch($job);

        return $payload;
    }

    /**
     * Queue a billing event, at most once per $key however many times the store or
     * Stripe reports the same thing.
     *
     * @param  string $key    What makes this event unique, e.g. a transaction id.
     * @param  array  $fields Billing fields (plan, amount, ...). Empty values are left out.
     * @return bool   False when it had already been queued.
     */
    public function sendBilling(string $event, User $user, string $key, array $fields): bool
    {
        if (!in_array($event, self::BILLING_EVENTS, true)) {
            throw new \InvalidArgumentException("Unknown billing event: {$event}");
        }

        $eventId = substr('evt_' . $event . '_ee_' . preg_replace('/[^A-Za-z0-9_.-]/', '', $key), 0, 190);

        $base = $this->basePayload($event, $user);
        unset($base['plan']); // the base payload describes the free trial, not what was bought

        $payload = array_merge($base, $fields, ['event' => $event, 'event_id' => $eventId]);
        $payload = array_filter($payload, fn ($value) => $value !== null && $value !== '');
        if (($payload['platform'] ?? null) === 'unknown') {
            unset($payload['platform']);
        }

        return DB::transaction(function () use ($event, $eventId, $user, $payload) {
            $claimed = DB::table('billing_event_claims')->insertOrIgnore([
                'event_id' => $eventId,
                'event' => $event,
                'user_id' => $user->id,
                'transaction_id' => $payload['transaction_id'] ?? null,
                'created_at' => now(),
            ]);
            if (!$claimed) {
                return false;
            }

            // Retry timing from the event webhook spec: three retries, after 1, 5 and 30 minutes.
            $job = new SendAppEventWebhook($payload);
            $job->tries = 4;
            $job->backoff = [60, 300, 1800];
            dispatch($job);

            return true;
        });
    }

    public function basePayload(string $event, User $user, ?string $idSuffix = null): array
    {
        // Trial length comes from the promo code used at signup (or the 3-month default),
        // so derive it from the stored dates rather than a fixed expo rule.
        $trialStart = $user->trial_started_at ? Carbon::parse($user->trial_started_at) : null;
        $trialEnd = $user->trial_ends_at ? Carbon::parse($user->trial_ends_at) : null;
        $trialMonths = ($trialStart && $trialEnd)
            ? max(1, (int) round($trialStart->floatDiffInMonths($trialEnd)))
            : ($user->is_expo ? 6 : 3);
        if (!$trialStart && $trialEnd) {
            $trialStart = $trialEnd->copy()->subMonths($trialMonths);
        }

        $company = $user->company->name ?? $user->company_name ?? '';

        return [
            'event' => $event,
            'event_id' => 'evt_' . $event . '_' . $user->id . ($idSuffix ? '_' . preg_replace('/[^A-Za-z0-9_.-]/', '', $idSuffix) : ''),
            'occurred_at' => now('UTC')->format('Y-m-d\TH:i:s\Z'),
            'product' => self::PRODUCT,
            'user_id' => (string) $user->id,
            'email' => (string) $user->email,
            'first_name' => (string) ($user->first_name ?? ''),
            'last_name' => (string) ($user->last_name ?? ''),
            'company' => (string) $company,
            'phone' => (string) ($user->phone ?? ''),
            'platform' => SendAppEventWebhook::platformForUser($user->id),
            'trial_months' => $user->trial_used ? $trialMonths : null,
            'trial_start' => $trialStart ? $trialStart->toDateString() : null,
            'trial_end' => $trialEnd ? $trialEnd->toDateString() : null,
            'sign_up_date' => $user->created_at ? Carbon::parse($user->created_at)->toDateString() : null,
            'trial_end_date' => $trialEnd ? $trialEnd->toDateString() : null,
            'source' => self::normaliseSource($user->source),
            'promo_code' => $user->signup_promo_code_id
                ? optional(\App\Models\PromoCode::find($user->signup_promo_code_id))->code
                : null,
            'plan' => 'free',
        ];
    }

    public static function normaliseSource(?string $source): string
    {
        $source = strtolower(trim((string) $source));

        return in_array($source, \App\Models\PromoCode::SOURCES, true) ? $source : \App\Models\PromoCode::DEFAULT_SOURCE;
    }

    /** RevenueCat store name -> platform value expected by the webhook. */
    public static function platformFromStore(?string $store): string
    {
        switch (strtolower((string) $store)) {
            case 'app_store':
            case 'mac_app_store':
                return 'ios';
            case 'play_store':
            case 'amazon':
                return 'android';
            default:
                return 'unknown';
        }
    }
}

<?php

namespace App\Services;

use App\Jobs\SendAppEventWebhook;
use App\Models\User;
use Carbon\Carbon;

/**
 * Builds the payload agreed with marketing for the Make.com app-events webhook
 * and queues it. Events: signed_up, trial_started, trial_ending, upgraded.
 */
class AppEventWebhook
{
    public const EVENTS = ['signed_up', 'trial_started', 'trial_ending', 'upgraded'];

    /**
     * @param array       $overrides   Fields to force, e.g. ['platform' => 'ios', 'plan' => 'AI Profit'].
     * @param string|null $idSuffix    Extra uniqueness for event_id (e.g. a store transaction id for upgrades).
     * @param bool        $afterCommit Dispatch only once the surrounding DB transaction commits.
     */
    public function send(string $event, User $user, array $overrides = [], ?string $idSuffix = null, bool $afterCommit = false): array
    {
        if (!in_array($event, self::EVENTS, true)) {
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

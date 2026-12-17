<?php

namespace App\Services;

use App\Models\Membership;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Str;

/**
 * Turns what RevenueCat reports into the billing events of the event webhook spec.
 * Subscriptions are sold only through RevenueCat. Reporting only: nothing here changes
 * a subscription or the access it gives.
 */
class BillingEvents
{
    public function __construct(private AppEventWebhook $webhook)
    {
    }

    /** A RevenueCat webhook event. Never throws: reporting must not break purchase processing. */
    public function fromRevenueCat(User $user, array $event): void
    {
        $this->quietly(fn () => $this->revenueCat($user, $event));
    }

    private function revenueCat(User $user, array $event): void
    {
        $storeName = strtoupper((string) ($event['store'] ?? ''));
        $store = [
            'APP_STORE' => 'app_store', 'MAC_APP_STORE' => 'app_store',
            'PLAY_STORE' => 'google_play', 'AMAZON' => 'amazon',
            'STRIPE' => 'stripe',
        ][$storeName] ?? null;

        $sandbox = strtoupper((string) ($event['environment'] ?? '')) === 'SANDBOX';
        if (!$store || !$this->shouldReport($user, $sandbox)) {
            return;
        }

        $type = strtoupper((string) ($event['type'] ?? ''));
        $transaction = (string) ($event['transaction_id'] ?? '');
        $original = (string) ($event['original_transaction_id'] ?? '') ?: $transaction;
        $eventRef = (string) ($event['id'] ?? '') ?: $original . '_' . ($event['event_timestamp_ms'] ?? '');
        $price = round((float) ($event['price'] ?? 0), 2); // USD; 0 for trials, negative for refunds
        $wasPaidPeriod = strtoupper((string) ($event['period_type'] ?? '')) !== 'TRIAL';
        $productId = (string) ($event['product_id'] ?? '');
        $membership = Membership::findForStoreProduct(strtolower($storeName), $productId);

        $fields = [
            'occurred_at' => $this->time(isset($event['event_timestamp_ms']) ? $event['event_timestamp_ms'] / 1000 : null),
            'platform' => AppEventWebhook::platformFromStore(strtolower($storeName)),
            'plan' => $productId,
            'plan_id' => $membership ? (string) $membership->id : null,
            'plan_name' => $membership?->title,
            'billing_period' => $this->period($membership?->getRenewableTypeForProduct(strtolower($storeName), $productId)),
            // Stays the same across renewals; each charge has its own transaction_id.
            'subscription_id' => $original,
            'transaction_id' => $transaction,
            'store' => $store,
        ];
        $money = $price != 0.0 ? ['amount' => abs($price), 'currency' => 'USD'] : [];

        switch ($type) {
            case 'INITIAL_PURCHASE':
            case 'RENEWAL':
            case 'NON_RENEWING_PURCHASE':
                if ($price <= 0) {
                    return; // free trial or free access: nothing was charged
                }
                $converted = $type === 'RENEWAL' && !empty($event['is_trial_conversion']);
                $fields['is_renewal'] = $type === 'RENEWAL' && !$converted;

                if ($type === 'INITIAL_PURCHASE' || $converted) {
                    $this->webhook->sendBilling('subscription_started', $user, $original, $fields + $money);
                }
                $this->webhook->sendBilling('payment_succeeded', $user, $transaction ?: $eventRef, $fields + $money);
                break;

            case 'BILLING_ISSUE':
                // The transaction_id on this notice is an earlier, successful charge, so it is
                // left out. A failed attempt has its own id.
                unset($fields['transaction_id']);
                $this->webhook->sendBilling('payment_failed', $user, $eventRef,
                    $fields + $money + ['payment_attempt_id' => $eventRef]);
                break;

            case 'CANCELLATION':
                $reason = strtoupper((string) ($event['cancel_reason'] ?? ''));
                if ($reason === 'CUSTOMER_SUPPORT') {
                    // This is how a store refund arrives; transaction_id is the refunded payment.
                    // Keyed by the notice, not the payment, so a second partial refund is not dropped.
                    $this->webhook->sendBilling('refunded', $user, $eventRef,
                        $fields + $money + ['refund_id' => $eventRef]);
                } elseif ($reason !== 'BILLING_ERROR' && $wasPaidPeriod) {
                    // BILLING_ERROR is a failed charge (payment_failed), not the user cancelling.
                    $this->webhook->sendBilling('subscription_cancelled', $user, $eventRef,
                        $fields + ['cancel_reason' => strtolower($reason)]);
                }
                break;

            case 'EXPIRATION':
                if ($wasPaidPeriod) {
                    $this->webhook->sendBilling('subscription_expired', $user, $eventRef,
                        $fields + ['cancel_reason' => strtolower((string) ($event['expiration_reason'] ?? ''))]);
                }
                break;
        }
    }

    private function period(?string $type): ?string
    {
        return ['month' => 'monthly', 'year' => 'annual'][strtolower((string) $type)] ?? null;
    }

    private function time($timestamp): string
    {
        return ($timestamp ? Carbon::createFromTimestamp((int) $timestamp) : now())->utc()->format('Y-m-d\TH:i:s\Z');
    }

    /** Sandbox purchases would be counted as revenue, so only test accounts pass. */
    private function shouldReport(User $user, bool $testPurchase): bool
    {
        return !$testPurchase
            || filter_var(config('services.make.send_sandbox'), FILTER_VALIDATE_BOOLEAN)
            || Str::endsWith(strtolower((string) $user->email), '@example.com');
    }

    private function quietly(\Closure $report): void
    {
        try {
            $report();
        } catch (\Throwable $e) {
            report($e);
        }
    }
}

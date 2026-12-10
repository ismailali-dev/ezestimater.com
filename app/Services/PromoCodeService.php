<?php

namespace App\Services;

use App\Exceptions\PromoCodeException;
use App\Models\Membership;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Models\Subscription;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Validates a promo code against the plans a user is buying and records what it was used for.
 */
class PromoCodeService
{
    /**
     * Find an active, in-window promo code or throw with a user-facing message.
     */
    public function resolve($code, ?User $user = null): PromoCode
    {
        $promo = PromoCode::findByCode($code);

        if (!$promo || !$promo->is_active) {
            throw new PromoCodeException('The promo code you entered is invalid.');
        }
        if (!$promo->hasStarted()) {
            throw new PromoCodeException('The promo code you entered is not active yet.');
        }
        if ($promo->hasExpired()) {
            throw new PromoCodeException('This promo code has expired.');
        }
        if ($promo->hasReachedLimit()) {
            throw new PromoCodeException('This promo code has reached its usage limit.');
        }
        if ($user && $promo->hasReachedUserLimit($user)) {
            throw new PromoCodeException('You have already used this promo code.');
        }

        $promo->load('memberships');

        return $promo;
    }

    /**
     * Normalise a billing duration: "month"/"monthly" -> month, "year"/"yearly"/"annual" -> year.
     */
    public static function normalizeRenewableType($type): ?string
    {
        $type = strtolower(trim((string) $type));
        if ($type === '') {
            return null;
        }
        if (in_array($type, ['month', 'monthly', 'mon'], true)) {
            return 'month';
        }
        if (in_array($type, ['year', 'yearly', 'annual', 'annually', 'ann'], true)) {
            return 'year';
        }

        return $type;
    }

    /**
     * Price out a set of plans with the code applied.
     *
     * @param  Collection|Membership[] $memberships
     * @return array{promo_code: PromoCode, renewable_type: ?string, lines: array, subtotal: float, discount: float, total: float}
     */
    public function quote($code, $memberships, $renewableType = null, ?User $user = null): array
    {
        $memberships = $memberships instanceof Collection ? $memberships : collect($memberships);
        if ($memberships->isEmpty()) {
            throw new PromoCodeException('Select at least one membership plan.');
        }

        $promo = $this->resolve($code, $user);
        $renewableType = static::normalizeRenewableType($renewableType);

        if (!$promo->hasPurchaseDiscount()) {
            throw new PromoCodeException('This promo code can only be used when creating a new account.');
        }

        if (!$promo->appliesToRenewableType($renewableType)) {
            throw new PromoCodeException(sprintf(
                'This promo code is only valid for %s plans.',
                strtolower($promo->renewable_types_label)
            ));
        }

        $lines = [];
        $subtotal = 0.0;
        $discount = 0.0;
        $applied = 0;

        foreach ($memberships as $membership) {
            $amount = round((float) $membership->getRawOriginal('amount'), 2);
            $lineDiscount = $promo->appliesToMembership($membership) ? $promo->discountFor($amount) : 0.0;
            if ($lineDiscount > 0) {
                $applied++;
            }

            $lines[] = [
                'membership_id' => $membership->id,
                'title' => $membership->title,
                'slug' => $membership->slug,
                'amount' => $amount,
                'discount' => $lineDiscount,
                'total' => round($amount - $lineDiscount, 2),
                'promo_applied' => $lineDiscount > 0,
            ];

            $subtotal += $amount;
            $discount += $lineDiscount;
        }

        if ($applied === 0) {
            $names = $promo->memberships->pluck('title')->implode(', ');
            throw new PromoCodeException($names !== ''
                ? "This promo code is only valid for: {$names}."
                : 'This promo code does not apply to the selected plans.');
        }

        return [
            'promo_code' => $promo,
            'renewable_type' => $renewableType,
            'lines' => $lines,
            'subtotal' => round($subtotal, 2),
            'discount' => round($discount, 2),
            'total' => round($subtotal - $discount, 2),
        ];
    }

    /**
     * Validate a code entered at signup and return what it grants.
     *
     * @return array{promo_code: PromoCode, months: int, memberships: Collection}
     */
    public function resolveForSignup($code, ?User $user = null): array
    {
        $promo = $this->resolve($code, $user);

        if (!$promo->grantsSignupAccess()) {
            throw new PromoCodeException('This promo code can only be used when purchasing a plan.');
        }

        return [
            'promo_code' => $promo,
            'months' => $promo->signupMonths(),
            'memberships' => $promo->coveredMemberships(),
        ];
    }

    /**
     * Persist ONE redemption for a signup or checkout, covering every plan it included,
     * and count it once on the code.
     *
     * @param array<int, array{membership: Membership, subscription?: ?Subscription, original: float, discount: float}> $items
     */
    public function recordRedemption(
        PromoCode $promo,
        User $user,
        array $items,
        ?string $renewableType,
        string $platform = 'stripe'
    ): ?PromoCodeRedemption {
        $items = array_values(array_filter($items, fn ($item) => !empty($item['membership'])));
        if (empty($items)) {
            return null;
        }

        return DB::transaction(function () use ($promo, $user, $items, $renewableType, $platform) {
            $original = round(array_sum(array_map(fn ($i) => (float) $i['original'], $items)), 2);
            $discount = round(array_sum(array_map(fn ($i) => (float) $i['discount'], $items)), 2);
            $single = count($items) === 1 ? $items[0] : null;

            $redemption = PromoCodeRedemption::create([
                'promo_code_id' => $promo->id,
                'user_id' => $user->id,
                'membership_id' => $single ? $single['membership']->id : null,
                'subscription_id' => $single && !empty($single['subscription']) ? $single['subscription']->id : null,
                'plans_count' => count($items),
                'plans' => implode(', ', array_map(fn ($i) => $i['membership']->title, $items)),
                'renewable_type' => $renewableType,
                'platform' => $platform,
                'original_amount' => $original,
                'discount_amount' => $discount,
                'final_amount' => round($original - $discount, 2),
            ]);

            PromoCode::whereKey($promo->id)->increment('redemptions_count');
            $promo->redemptions_count = (int) $promo->redemptions_count + 1;

            return $redemption;
        });
    }

    /** Lines from quote() keyed by membership id, for quick lookup while creating subscriptions. */
    public static function linesByMembership(array $quote): array
    {
        $byId = [];
        foreach ($quote['lines'] as $line) {
            $byId[$line['membership_id']] = $line;
        }

        return $byId;
    }
}

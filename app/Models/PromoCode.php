<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PromoCode extends Model
{
    use HasFactory;

    const TYPE_PERCENT = 'percent';
    const TYPE_FIXED = 'fixed';

    const DURATION_ONCE = 'once';
    const DURATION_REPEATING = 'repeating';
    const DURATION_FOREVER = 'forever';

    const RENEWABLE_TYPES = ['month', 'year'];

    /** Lead sources reported to the GHL webhook. NULL on a code means the default, website. */
    const SOURCES = ['website', 'expo', 'email', 'cold_call', 'survey'];
    const DEFAULT_SOURCE = 'website';

    protected $guarded = ['id'];

    // renewable_types is kept as a raw JSON string (no array cast) because Voyager's
    // select_multiple views json_decode() the attribute themselves; use renewableTypes().
    protected $casts = [
        'starts_at' => 'datetime',
        'expires_at' => 'datetime',
        'is_active' => 'boolean',
        'discount_value' => 'float',
        'max_redemptions' => 'integer',
        'max_redemptions_per_user' => 'integer',
        'redemptions_count' => 'integer',
        'discount_duration_months' => 'integer',
        'trial_months' => 'integer',
    ];

    protected static function booted()
    {
        static::saving(function (PromoCode $promo) {
            $promo->code = static::normalizeCode($promo->code);
            $promo->source = in_array($promo->source, self::SOURCES, true) && $promo->source !== self::DEFAULT_SOURCE ? $promo->source : null;

            if (!in_array($promo->discount_duration, [self::DURATION_ONCE, self::DURATION_REPEATING, self::DURATION_FOREVER], true)) {
                $promo->discount_duration = self::DURATION_ONCE;
            }
            if ($promo->discount_duration !== self::DURATION_REPEATING) {
                $promo->discount_duration_months = null;
            }

            // Voyager's multi-select posts a JSON string; keep only known durations.
            $types = $promo->renewable_types;
            if (is_string($types)) {
                $types = json_decode($types, true) ?: [];
            }
            $types = array_values(array_intersect(self::RENEWABLE_TYPES, array_map('strtolower', (array) $types)));
            $promo->renewable_types = $types ? json_encode($types) : null;

            // A Stripe coupon is immutable, so a changed discount needs a fresh one.
            if ($promo->exists && $promo->isDirty(['discount_type', 'discount_value', 'discount_duration', 'discount_duration_months'])) {
                $promo->stripe_coupon_id = null;
            }
        });
    }

    /**
     * Uppercase the code and drop every space, control and invisible character. Mobile keyboards
     * and pasted text add non-breaking and zero-width characters that trim() leaves behind.
     */
    public static function normalizeCode($code): string
    {
        $code = (string) $code;
        $clean = preg_replace('/[\p{Z}\p{Cc}\p{Cf}]+/u', '', $code);

        return strtoupper($clean ?? trim($code));
    }

    public static function findByCode($code): ?self
    {
        $code = static::normalizeCode($code);
        if ($code === '') {
            return null;
        }

        return static::where('code', $code)->first();
    }

    public function memberships(): BelongsToMany
    {
        return $this->belongsToMany(Membership::class, 'promo_code_membership');
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(PromoCodeRedemption::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** Billing durations this code is valid for; an empty list means any duration. */
    public function renewableTypes(): array
    {
        $types = $this->getAttribute('renewable_types');
        if (is_string($types)) {
            $types = json_decode($types, true) ?: [];
        }

        return array_values(array_intersect(self::RENEWABLE_TYPES, (array) ($types ?: [])));
    }

    public function appliesToRenewableType(?string $renewableType): bool
    {
        $allowed = $this->renewableTypes();
        if (empty($allowed)) {
            return true;
        }

        return $renewableType !== null && in_array(strtolower($renewableType), $allowed, true);
    }

    /** An empty plan list means the code applies to every membership plan. */
    public function appliesToMembership($membership): bool
    {
        $membershipId = $membership instanceof Membership ? $membership->id : (int) $membership;
        $ids = $this->relationLoaded('memberships')
            ? $this->memberships->pluck('id')->all()
            : $this->memberships()->pluck('memberships.id')->all();

        return empty($ids) || in_array($membershipId, $ids);
    }

    public function hasStarted(?Carbon $at = null): bool
    {
        return !$this->starts_at || $this->starts_at->lte($at ?: now());
    }

    public function hasExpired(?Carbon $at = null): bool
    {
        return $this->expires_at && $this->expires_at->lt($at ?: now());
    }

    public function hasReachedLimit(): bool
    {
        return $this->max_redemptions !== null && $this->redemptions_count >= $this->max_redemptions;
    }

    public function redemptionsByUser($user): int
    {
        $userId = $user instanceof User ? $user->id : (int) $user;

        return $this->redemptions()->where('user_id', $userId)->count();
    }

    public function hasReachedUserLimit($user): bool
    {
        if ($this->max_redemptions_per_user === null) {
            return false;
        }

        return $this->redemptionsByUser($user) >= $this->max_redemptions_per_user;
    }

    /** Months of free access the code gives when entered at signup ("Free Signup Access" in the admin). */
    public function signupMonths(): int
    {
        return max(0, (int) $this->trial_months);
    }

    /** True when the code can be entered at signup; codes without months are checkout-only. */
    public function grantsSignupAccess(): bool
    {
        return $this->signupMonths() > 0;
    }

    /** True when the code takes money off a purchase (as opposed to signup-only codes). */
    public function hasPurchaseDiscount(): bool
    {
        return (float) $this->discount_value > 0;
    }

    /** Plans the code covers; every plan when none were selected. */
    public function coveredMemberships()
    {
        $selected = $this->relationLoaded('memberships') ? $this->memberships : $this->memberships()->get();

        return $selected->isEmpty() ? Membership::all() : $selected;
    }

    /** Discount for a single plan price, never more than the price itself. */
    public function discountFor(float $amount): float
    {
        if ($this->discount_type === self::TYPE_PERCENT) {
            $discount = $amount * ($this->discount_value / 100);
        } else {
            $discount = $this->discount_value;
        }

        return round(max(0, min($amount, $discount)), 2);
    }

    public function getDiscountLabelAttribute(): string
    {
        if (!$this->hasPurchaseDiscount()) {
            return $this->grantsSignupAccess() ? "{$this->signupMonths()} months free at signup" : 'No discount';
        }
        if ($this->discount_type === self::TYPE_PERCENT) {
            return rtrim(rtrim(number_format($this->discount_value, 2, '.', ''), '0'), '.') . '% off';
        }

        return '$' . number_format($this->discount_value, 2) . ' off';
    }

    public function getRenewableTypesLabelAttribute(): string
    {
        $types = $this->renewableTypes();
        if (empty($types)) {
            return 'Monthly & Yearly';
        }

        return implode(' & ', array_map(function ($type) {
            return $type === 'month' ? 'Monthly' : 'Yearly';
        }, $types));
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'code' => $this->code,
            'name' => $this->name,
            'description' => $this->description,
            'discount_type' => $this->discount_type,
            'discount_value' => (float) $this->discount_value,
            'discount_label' => $this->discount_label,
            'discount_duration' => $this->discount_duration,
            'discount_duration_months' => $this->discount_duration_months,
            'trial_months' => $this->trial_months,
            'source' => $this->source ?: self::DEFAULT_SOURCE,
            'renewable_types' => $this->renewableTypes(),
            'expires_at' => optional($this->expires_at)->toDateTimeString(),
        ];
    }
}

<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Yajra\DataTables\Html\Editor\Fields\BelongsTo;

class Membership extends Model
{
    use HasFactory;

    const SUBSCRIPTION_TEMPLATE = 'template';
    const SUBSCRIPTION_REMOTE_SIGNATURE = 'remote-signature';
    const SUBSCRIPTION_AUTO_POST_JOBS_FOR_BIDS = 'auto-post-jobs-for-bids';
    const SUBSCRIPTION_AI_TAKEOFF = 'ai-takeoff';
    const SUBSCRIPTION_INVOICE = 'invoice';
    const SUBSCRIPTION_MULTI_USER_ACCESS = 'multi_user_access';
    const SUBSCRIPTION_HOME_DEPOT_SUPPORT = 'home_depot_support';
    const SUBSCRIPTION_CODE_BOOK_SUPPORT = "code_book_support";
    const SUBSCRIPTION_GLOBAL_SETTING_SUPPORT = "global_setting_support";
    const SUBSCRIPTION_CREDIT_CARD_SUPPORT = "credit_card_support";

    

    protected $guarded = ['id'];

    public function user():BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function subscriptions():HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    /** Promo codes explicitly limited to this plan. */
    public function promoCodes(): BelongsToMany
    {
        return $this->belongsToMany(PromoCode::class, 'promo_code_membership');
    }

    private static function storeProductCandidates($store, $productId): array
    {
        if (!in_array($store, ['play_store', 'app_store'], true) || !is_string($productId) || $productId === '') {
            return [];
        }

        $candidates = [$productId];
        // Older Google mappings contain only the base plan, without the subscription prefix.
        if ($store === 'play_store' && substr_count($productId, ':') === 1) {
            [$product, $basePlan] = explode(':', $productId, 2);
            if ($product !== '' && $basePlan !== '') {
                $candidates[] = $basePlan;
            }
        }

        return $candidates;
    }

    public static function findForStoreProduct($store, $productId): ?self
    {
        foreach (self::storeProductCandidates($store, $productId) as $candidate) {
            $matches = static::where(function ($query) use ($store, $candidate) {
                $query->where($store . '_monthly_product_id', $candidate)
                    ->orWhere($store . '_yearly_product_id', $candidate);
            })->limit(2)->get();

            if ($matches->isNotEmpty()) {
                // Prefer an exact ID; never choose arbitrarily between memberships or periods.
                if ($matches->count() !== 1) {
                    return null;
                }
                $membership = $matches->first();
                return $membership->getRenewableTypeForProduct($store, $productId) !== null
                    ? $membership : null;
            }
        }

        return null;
    }

    public function getRenewableTypeForProduct($store, $productId)
    {
        foreach (self::storeProductCandidates($store, $productId) as $candidate) {
            $monthly = $this->getAttribute($store . '_monthly_product_id') === $candidate;
            $yearly = $this->getAttribute($store . '_yearly_product_id') === $candidate;
            if ($monthly || $yearly) {
                return $monthly && $yearly ? null : ($monthly ? 'month' : 'year');
            }
        }
    
        return null; // fallback
    }


}

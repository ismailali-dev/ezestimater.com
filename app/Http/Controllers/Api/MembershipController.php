<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Membership;
use App\Models\Subscription;
use App\Models\User;
use App\Services\PromoCodeService;
use App\Exceptions\PromoCodeException;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Stripe\Stripe;
use Stripe\Customer;
use Stripe\Subscription as StripeSubscription;
use Stripe\PaymentMethod;

class MembershipController extends ResponseController
{
    //

    public function index(): JsonResponse
    {
        $memberships = Membership::all();
    
        $user = auth()->user();
        
        foreach ($memberships as $membership) {
            $membership->is_subscribed = $user ? $user->hasSubscription($membership->slug) : false;
        }
    
        $this->response_data["status"] = true;
        $this->response_data["data"] = $memberships;
    
        return $this->sendJsonResponse();
    }
    
 public function checkSubscriptions(Request $request): JsonResponse
{
    // Validate request
    $request->validate([
        'product_ids' => 'required|array',
        'product_ids.*' => 'required|string'
    ]);

    $user = auth()->user();
    $results = [];

    // Preload all active subscriptions for the user, grouped by slug + type
    $userSubscriptions = $user
        ? $user->subscriptions()
            ->with('promoCode:id,code')
            ->where('is_active', 1)
            ->where(function ($query) {
                $query->where(function ($q) {
                    $q->where('is_cancelled', 0)
                      ->where(function ($q2) {
                          $q2->whereNull('ends_at')
                             ->orWhere('ends_at', '>=', now());
                      });
                })->orWhere(function ($q) {
                    $q->where('is_cancelled', 1)
                      ->where('ends_at', '>=', now());
                });
            })
            ->get()
            ->groupBy(function ($sub) {
                return $sub->slug . '_' . $sub->renewable_type; // unique key per slug/type
            })
        : collect();

    foreach ($request->product_ids as $productId) {
        // Billing period comes from the mapped column, not the product's spelling.
        $type = null;

        // Find the membership by matching product ID
        $membership = Membership::where(function ($query) use ($productId) {
            $query->where('app_store_yearly_product_id', $productId)
                  ->orWhere('app_store_monthly_product_id', $productId)
                  ->orWhere('play_store_yearly_product_id', $productId)
                  ->orWhere('play_store_monthly_product_id', $productId);
        })->first();

        if ($membership) {
            foreach (['app_store', 'play_store'] as $store) {
                if ($membership->getAttribute($store . '_monthly_product_id') === $productId ||
                    $membership->getAttribute($store . '_yearly_product_id') === $productId) {
                    $type = $membership->getRenewableTypeForProduct($store, $productId);
                    break;
                }
            }
        } else {
            $membership = Membership::findForStoreProduct('play_store', $productId);
            if ($membership) {
                $type = $membership->getRenewableTypeForProduct('play_store', $productId);
            }
        }

        // If membership not found, mark as unsubscribed
        if (!$membership) {
            $results[] = [
                'product_id' => $productId,
                'membership_slug' => null,
                'type' => $type,
                'is_subscribed' => false,
                'is_admin_allowed' => false,
                'plan_label' => null,
                'expires_at' => null,
                'promo_code' => null,
            ];
            continue;
        }

        // Lookup subscription from preloaded grouped subscriptions
        $key = $membership->slug . '_' . $type;
        $subscription = $userSubscriptions->get($key)?->first();

        $results[] = [
            'product_id' => $productId,
            'membership_slug' => $membership->slug,
            'type' => $type,
            'is_subscribed' => $subscription ? true : false,
            'is_admin_allowed' => $subscription ? (bool)$subscription->is_admin_allowed : false,
        ] + $this->accessInfo($userSubscriptions->get($key), $user);
    }

    $this->response_data["status"] = true;
    $this->response_data["data"] = $results;

    return $this->sendJsonResponse();
}

    /**
     * Label, expiry and promo code for the access a user holds on a plan.
     *
     * Signup trials are saved as admin-allowed rows that end with the user's trial, so an
     * admin-allowed row ending on any other date was granted from the admin panel.
     * When a user holds several, the one that stays valid longest is the one shown.
     * Paid (store) plans get an expiry but no label; a row with no end date gives no expiry.
     * The promo code is read from the row that decides the plan (the free grant if there is
     * one, otherwise the first row).
     */
    private function accessInfo(?Collection $subscriptions, ?User $user): array
    {
        $none = ['plan_label' => null, 'expires_at' => null, 'promo_code' => null];

        if (!$subscriptions) {
            return $none;
        }

        $validFor = fn ($sub) => $sub->ends_at ? $sub->ends_at->getTimestamp() : PHP_INT_MAX;

        $grant = $subscriptions->filter(fn ($sub) => $sub->is_admin_allowed)
            ->sortByDesc($validFor)
            ->first();

        $promoCode = ($grant ?: $subscriptions->first())?->promoCode?->code;

        if (!$grant) {
            // ends_at, not renewable_date: the store webhook moves only ends_at on renewal.
            $paid = $subscriptions->sortByDesc($validFor)->first();

            return array_merge($none, [
                'expires_at' => $paid?->ends_at?->toDateString(),
                'promo_code' => $promoCode,
            ]);
        }

        $label = 'Admin Granted';

        if ($user && $user->trial_used && $user->trial_ends_at && $grant->ends_at) {
            $trialEnd = Carbon::parse($user->trial_ends_at);

            if (abs($grant->ends_at->getTimestamp() - $trialEnd->getTimestamp()) <= 60) {
                $label = $this->trialMonths($user) . ' Month Free Plan';
            }
        }

        return [
            'plan_label' => $label,
            'expires_at' => $grant->ends_at ? $grant->ends_at->toDateString() : null,
            'promo_code' => $promoCode,
        ];
    }

    /** Trial length in months, derived from the stored dates the same way the app-event webhook does. */
    private function trialMonths(User $user): int
    {
        if ($user->trial_started_at && $user->trial_ends_at) {
            return max(1, (int) round(
                Carbon::parse($user->trial_started_at)->floatDiffInMonths(Carbon::parse($user->trial_ends_at))
            ));
        }

        return $user->is_expo ? 6 : 3;
    }


    public function membershipById(Request $request, PromoCodeService $promoCodeService):JsonResponse
    {
        $memberships = Membership::whereIn("id",$request->id)->get();
        $this->response_data["status"] = true;
        $this->response_data["data"] = [
            "memberships" => $memberships,
            "total" => $memberships->sum("amount")
        ];

        // Optional promo code: return the discounted total alongside the plain one.
        if (trim((string) $request->input('promo_code')) !== '') {
            try {
                $quote = $promoCodeService->quote(
                    $request->input('promo_code'),
                    $memberships,
                    $request->input('renewable_type'),
                    auth()->user()
                );
                $this->response_data["data"]["promo_code"] = $quote['promo_code']->toApiArray();
                $this->response_data["data"]["discount"] = $quote['discount'];
                $this->response_data["data"]["total_after_discount"] = $quote['total'];
            } catch (PromoCodeException $e) {
                $this->response_data["data"]["promo_code"] = null;
                $this->response_data["data"]["promo_code_error"] = $e->getMessage();
            }
        }

        return  $this->sendJsonResponse();
    }

    public function testStripe(Request $request)
    {
        $paymentMethod = null;
        Stripe::setApiKey(env('STRIPE_SECRET'));
        $customer = Customer::retrieve("cus_PnDQw4mgpV47hC");



/*
        $paymentMethod = PaymentMethod::create([
            'type' => 'card',
            'card' => [
                'token' => 'tok_1OxovuItMIhfPIHRvjf3CmlX', // Token representing the card details
            ],
        ]);

        $paymentMethod->attach(['customer' => $customer->id]);

        $customer->invoice_settings->default_payment_method = $paymentMethod->id;

        $customer->invoice_settings->default_payment_method = $paymentMethod->id;
        $customer->save();*/
//
//        $subscription = null;
        $subscription = StripeSubscription::create([
            'customer' => $customer->id,
            'items' => [
                [
                    'price' => "price_1OxceLItMIhfPIHRyfyWmJvw", // Stripe price ID associated with the product
                ],
            ],
        ]);

//        $customer = Customer::create([
//            'email' => auth()->user()->email,
//        ]);
        dd($subscription,$paymentMethod,$customer);
    }






}

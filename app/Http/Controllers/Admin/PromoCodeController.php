<?php

namespace App\Http\Controllers\Admin;

use App\Models\PromoCode;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use TCG\Voyager\Http\Controllers\VoyagerBaseController;

/**
 * Voyager BREAD controller for promo codes. Voyager's own rules cannot express
 * "unique except for the row being edited", so the code-specific checks live here.
 */
class PromoCodeController extends VoyagerBaseController
{
    public function store(Request $request)
    {
        $this->normalizeRequest($request);
        $this->validatePromoCode($request)->validate();

        return parent::store($request);
    }

    public function update(Request $request, $id)
    {
        $this->normalizeRequest($request);
        $this->validatePromoCode($request, $id)->validate();

        return parent::update($request, $id);
    }

    private function normalizeRequest(Request $request): void
    {
        $request->merge([
            'code' => PromoCode::normalizeCode($request->input('code')),
        ]);

        // Voyager writes NULL for any BREAD field missing from the request; keep sane defaults.
        if (!$request->has('is_active')) {
            $request->merge(['is_active' => 1]);
        }
        if (trim((string) $request->input('discount_duration')) === '') {
            $request->merge(['discount_duration' => PromoCode::DURATION_ONCE]);
        }
        if (trim((string) $request->input('discount_type')) === '') {
            $request->merge(['discount_type' => PromoCode::TYPE_PERCENT]);
        }
        if (trim((string) $request->input('discount_value')) === '') {
            $request->merge(['discount_value' => 0]);
        }

        // Voyager leaves optional numeric inputs as "" which MySQL rejects for integer columns.
        foreach (['discount_duration_months', 'trial_months', 'max_redemptions', 'max_redemptions_per_user'] as $field) {
            if ($request->has($field) && trim((string) $request->input($field)) === '') {
                $request->merge([$field => null]);
            }
        }
        foreach (['starts_at', 'expires_at', 'source'] as $field) {
            if ($request->has($field) && trim((string) $request->input($field)) === '') {
                $request->merge([$field => null]);
            }
        }

        // The multi-selects carry an empty "none" option; drop it so nothing blank is synced.
        foreach (['promo_code_belongstomany_membership_relationship', 'renewable_types'] as $field) {
            if ($request->has($field)) {
                $values = array_values(array_filter((array) $request->input($field), function ($value) {
                    return $value !== null && trim((string) $value) !== '';
                }));
                $request->merge([$field => $values]);
            }
        }
    }

    private function validatePromoCode(Request $request, $id = null)
    {
        return Validator::make($request->all(), [
            'code' => [
                'required', 'string', 'max:64', 'regex:/^[A-Z0-9_-]+$/',
                Rule::unique('promo_codes', 'code')->ignore($id),
            ],
            'discount_type' => ['required', Rule::in([PromoCode::TYPE_PERCENT, PromoCode::TYPE_FIXED])],
            'discount_value' => [
                'nullable', 'numeric', 'min:0',
                function ($attribute, $value, $fail) use ($request) {
                    if ($request->input('discount_type') === PromoCode::TYPE_PERCENT && (float) $value > 100) {
                        $fail('A percentage discount cannot be more than 100%.');
                    }
                    if ((float) $value <= 0 && (int) $request->input('trial_months') <= 0) {
                        $fail('Enter a discount value, or set "Free Signup Access (months)" for a signup code.');
                    }
                },
            ],
            'trial_months' => ['nullable', 'integer', 'min:1', 'max:36'],
            'source' => ['nullable', Rule::in(PromoCode::SOURCES)],
            'discount_duration' => ['nullable', Rule::in([PromoCode::DURATION_ONCE, PromoCode::DURATION_REPEATING, PromoCode::DURATION_FOREVER])],
            'discount_duration_months' => [
                'nullable', 'integer', 'min:1', 'max:36',
                Rule::requiredIf(fn () => $request->input('discount_duration') === PromoCode::DURATION_REPEATING),
            ],
            'renewable_types' => ['nullable', 'array'],
            'renewable_types.*' => [Rule::in(PromoCode::RENEWABLE_TYPES)],
            'starts_at' => ['nullable', 'date'],
            'expires_at' => ['nullable', 'date', 'after_or_equal:starts_at'],
            'max_redemptions' => ['nullable', 'integer', 'min:1'],
            'max_redemptions_per_user' => ['nullable', 'integer', 'min:1'],
        ], [
            'code.regex' => 'The promo code may only contain letters, numbers, dashes and underscores.',
            'discount_duration_months.required' => 'Enter how many months the discount should repeat for.',
            'expires_at.after_or_equal' => 'The "Valid Until" date must be after the "Valid From" date.',
        ], [
            'code' => 'promo code',
            'discount_value' => 'discount value',
            'discount_duration_months' => 'discount months',
            'trial_months' => 'free signup access',
            'renewable_types' => 'billing duration',
            'expires_at' => 'valid until',
            'starts_at' => 'valid from',
        ]);
    }
}

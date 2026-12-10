<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

class CreatePromoCodesTables extends Migration
{
    public function up()
    {
        Schema::create('promo_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code', 64)->unique();
            $table->string('name')->nullable();
            $table->text('description')->nullable();

            // What the code takes off the plan price.
            $table->enum('discount_type', ['percent', 'fixed'])->default('percent');
            $table->decimal('discount_value', 10, 2)->default(0);

            // How many billing cycles the discount lasts (mirrors a Stripe coupon).
            $table->enum('discount_duration', ['once', 'repeating', 'forever'])->default('once');
            $table->unsignedSmallInteger('discount_duration_months')->nullable();

            // Billing durations the code is valid for: ["month"], ["year"] or both. Empty = any.
            $table->json('renewable_types')->nullable();

            // Validity window and usage caps.
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->unsignedInteger('max_redemptions')->nullable();
            $table->unsignedInteger('max_redemptions_per_user')->nullable()->default(1);
            $table->unsignedInteger('redemptions_count')->default(0);

            $table->boolean('is_active')->default(true);
            $table->string('stripe_coupon_id')->nullable();
            $table->timestamps();
        });

        // One promo code -> many membership plans.
        Schema::create('promo_code_membership', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('promo_code_id');
            $table->unsignedBigInteger('membership_id');
            $table->unique(['promo_code_id', 'membership_id']);
            $table->index('membership_id');
        });

        Schema::create('promo_code_redemptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('promo_code_id')->index();
            $table->unsignedBigInteger('user_id')->index();
            $table->unsignedBigInteger('membership_id')->nullable()->index();
            $table->unsignedBigInteger('subscription_id')->nullable()->index();
            $table->string('renewable_type', 16)->nullable();
            $table->string('platform', 32)->default('stripe');
            $table->decimal('original_amount', 10, 2)->default(0);
            $table->decimal('discount_amount', 10, 2)->default(0);
            $table->decimal('final_amount', 10, 2)->default(0);
            $table->timestamps();
        });

        Schema::table('subscriptions', function (Blueprint $table) {
            $table->unsignedBigInteger('promo_code_id')->nullable()->after('membership_id')->index();
            $table->decimal('discount_amount', 10, 2)->nullable()->after('amount');
        });
    }

    public function down()
    {
        Schema::table('subscriptions', function (Blueprint $table) {
            $table->dropColumn(['promo_code_id', 'discount_amount']);
        });
        Schema::dropIfExists('promo_code_redemptions');
        Schema::dropIfExists('promo_code_membership');
        Schema::dropIfExists('promo_codes');
    }
}

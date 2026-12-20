<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add a flag controlling whether a subscription plan requires a real payment
     * gateway before the subscription is applied.
     *
     *   false (default) -> SubscriptionService applies the plan immediately (direct-add).
     *   true            -> SubscriptionService returns a "payment required" response and
     *                      does NOT assign the plan until a real gateway/webhook confirms
     *                      payment (Stripe-ready). Prevents accidental free plan upgrades
     *                      on launch if a plan is meant to be paid.
     *
     * Mirrors the existing payment_gateway_required flag on topup_packages.
     */
    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->boolean('payment_gateway_required')->default(false)->after('is_active');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->dropColumn('payment_gateway_required');
        });
    }
};

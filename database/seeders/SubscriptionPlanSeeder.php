<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Seed the baseline active subscription plans.
 *
 * The catalog is Starter / Pro / Enterprise only (the legacy 'free' and old
 * 'business'/'basic'/'premium' plans were removed by 2026_08_10_000006, which
 * reset subscription_plans). This seeder stays in sync with that baseline so a
 * fresh `db:seed --class=SubscriptionPlanSeeder` reproduces the exact same set.
 *
 * All plans here default to payment_gateway_required = false (direct-add /
 * immediate assignment) until real Stripe billing is wired.
 */
class SubscriptionPlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'slug' => 'starter',
                'code' => 'starter',
                'name' => 'Starter',
                'reveal_monthly_credits' => 300,
                'monthly_search_limit' => 1000,
                'daily_search_limit' => 200,
                'ai_gen_limit' => 100,
                'max_results_per_query' => 30,
                'price' => 19.00,
                'annual_price' => 190.00,
                'currency' => 'USD',
                'stripe_product_id' => null,
                'stripe_monthly_price_id' => null,
                'stripe_annual_price_id' => null,
                'is_active' => true,
                'payment_gateway_required' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'slug' => 'pro',
                'code' => 'pro',
                'name' => 'Pro',
                'reveal_monthly_credits' => 1000,
                'monthly_search_limit' => 10000,
                'daily_search_limit' => 800,
                'ai_gen_limit' => 300,
                'max_results_per_query' => 50,
                'price' => 49.00,
                'annual_price' => 490.00,
                'currency' => 'USD',
                'stripe_product_id' => null,
                'stripe_monthly_price_id' => null,
                'stripe_annual_price_id' => null,
                'is_active' => true,
                'payment_gateway_required' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'slug' => 'enterprise',
                'code' => 'enterprise',
                'name' => 'Enterprise',
                'reveal_monthly_credits' => 5000,
                'monthly_search_limit' => 50000,
                'daily_search_limit' => 2400,
                'ai_gen_limit' => 1000,
                'max_results_per_query' => 70,
                'price' => 99.00,
                'annual_price' => 990.00,
                'currency' => 'USD',
                'stripe_product_id' => null,
                'stripe_monthly_price_id' => null,
                'stripe_annual_price_id' => null,
                'is_active' => true,
                'payment_gateway_required' => false,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ];

        foreach ($plans as $plan) {
            DB::table('subscription_plans')->updateOrInsert(['slug' => $plan['slug']], $plan);
        }
    }
}

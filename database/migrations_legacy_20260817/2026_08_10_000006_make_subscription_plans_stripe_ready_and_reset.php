<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Make subscription_plans Stripe-ready (adopting plan_catalog patterns from
     * b2b_launch_layer_db) and add the per-query result cap, then reset the
     * active plans to the new Starter / Pro / Enterprise set (dropping Free).
     *
     * New columns (Stripe billing + quota alignment):
     *   code                     -> short machine code (starter/pro/enterprise)
     *   annual_price             -> recurring annual price
     *   currency                 -> ISO 4217 (default USD)
     *   stripe_monthly_price_id  -> Stripe Price id for the monthly cycle (reserved)
     *   stripe_annual_price_id   -> Stripe Price id for the annual cycle (reserved)
     *   max_results_per_query    -> cap on results returned per search query
     */
    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->string('code')->nullable()->after('slug');
            $table->decimal('annual_price', 8, 2)->default(0)->after('price');
            $table->string('currency', 3)->default('USD')->after('annual_price');
            $table->string('stripe_monthly_price_id')->nullable()->after('currency');
            $table->string('stripe_annual_price_id')->nullable()->after('stripe_monthly_price_id');
            $table->unsignedInteger('max_results_per_query')->default(30)->after('search_limit');
        });

        // Reset the plan catalog to the new Starter / Pro / Enterprise set.
        Schema::disableForeignKeyConstraints();
        DB::table('subscription_plans')->truncate();
        Schema::enableForeignKeyConstraints();

        $now = now();
        $plans = [
            [
                'slug' => 'starter',
                'code' => 'starter',
                'name' => 'Starter',
                'monthly_credits' => 300,
                'search_limit' => 1000,
                'ai_gen_limit' => 100,
                'max_results_per_query' => 30,
                'price' => 19.00,
                'annual_price' => 190.00,
                'currency' => 'USD',
                'stripe_monthly_price_id' => null,
                'stripe_annual_price_id' => null,
                'is_active' => true,
            ],
            [
                'slug' => 'pro',
                'code' => 'pro',
                'name' => 'Pro',
                'monthly_credits' => 1000,
                'search_limit' => 10000,
                'ai_gen_limit' => 300,
                'max_results_per_query' => 50,
                'price' => 49.00,
                'annual_price' => 490.00,
                'currency' => 'USD',
                'stripe_monthly_price_id' => null,
                'stripe_annual_price_id' => null,
                'is_active' => true,
            ],
            [
                'slug' => 'enterprise',
                'code' => 'enterprise',
                'name' => 'Enterprise',
                'monthly_credits' => 5000,
                'search_limit' => 50000,
                'ai_gen_limit' => 1000,
                'max_results_per_query' => 70,
                'price' => 99.00,
                'annual_price' => 990.00,
                'currency' => 'USD',
                'stripe_monthly_price_id' => null,
                'stripe_annual_price_id' => null,
                'is_active' => true,
            ],
        ];

        foreach ($plans as $plan) {
            $plan['created_at'] = $now;
            $plan['updated_at'] = $now;
            DB::table('subscription_plans')->insert($plan);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->dropColumn([
                'code',
                'annual_price',
                'currency',
                'stripe_monthly_price_id',
                'stripe_annual_price_id',
                'max_results_per_query',
            ]);
        });
    }
};

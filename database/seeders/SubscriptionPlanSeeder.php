<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class SubscriptionPlanSeeder extends Seeder
{
    public function run(): void
    {
        $plans = [
            [
                'slug' => 'free',
                'name' => 'Free Plan',
                'monthly_credits' => 5,
                'search_limit' => 100,
                // Note: You can add a 'per_query_limit' column to your table if you want to store the 30 
                'price' => 0.00,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'slug' => 'basic',
                'name' => 'Basic Plan',
                'monthly_credits' => 300,
                'search_limit' => 1000,
                'price' => 29.00,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'slug' => 'premium',
                'name' => 'Premium Plan',
                'monthly_credits' => 1000,
                'search_limit' => 10000,
                'price' => 99.00,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ];

        foreach ($plans as $plan) {
            DB::table('subscription_plans')->updateOrInsert(['slug' => $plan['slug']], $plan);
        }
    }
}

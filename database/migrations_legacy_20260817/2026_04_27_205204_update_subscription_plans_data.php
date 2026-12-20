<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Disable Foreign Keys to allow cleaning the table
        Schema::disableForeignKeyConstraints();
        DB::table('subscription_plans')->truncate();
        Schema::enableForeignKeyConstraints();

        // 2. Insert the 3 specific plans
        DB::table('subscription_plans')->insert([
            [
                'slug' => 'free',
                'name' => 'Free',
                'monthly_credits' => 5,
                'search_limit' => 100,
                'price' => 0.00,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'slug' => 'starter',
                'name' => 'Starter',
                'monthly_credits' => 50,
                'search_limit' => 1000,
                'price' => 29.00,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'slug' => 'business',
                'name' => 'Business',
                'monthly_credits' => 200,
                'search_limit' => 5000,
                'price' => 79.00,
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        // 3. Ensure all existing users are pointed to the 'Free' plan (ID 1)
        // This prevents the app from crashing if a user has an old ID
        $freePlanId = DB::table('subscription_plans')->where('slug', 'free')->value('id');
        DB::table('users')->update(['subscription_plan_id' => $freePlanId]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        // Optional: Revert to a single default plan if needed
    }
};

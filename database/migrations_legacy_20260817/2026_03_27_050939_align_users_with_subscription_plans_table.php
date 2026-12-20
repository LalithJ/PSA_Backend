<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration {
    public function up(): void
    {
        // 1. Get free plan ID
        $freePlanId = DB::table('subscription_plans')
            ->where('slug', 'free')
            ->value('id');

        if (!$freePlanId) {
            throw new \Exception("Seed subscription_plans first.");
        }

        // 2. Fill NULL values
        DB::table('users')
            ->whereNull('subscription_plan_id')
            ->update(['subscription_plan_id' => $freePlanId]);

        // 3. Fix schema safely (handle FK properly)
        Schema::table('users', function (Blueprint $table) {

            // Drop foreign key first
            $table->dropForeign(['subscription_plan_id']);
        });

        Schema::table('users', function (Blueprint $table) {

            // Modify column to NOT NULL
            $table->unsignedBigInteger('subscription_plan_id')
                  ->nullable(false)
                  ->change();
        });

        Schema::table('users', function (Blueprint $table) {

            // Re-add foreign key WITHOUT nullOnDelete
            $table->foreign('subscription_plan_id')
                  ->references('id')
                  ->on('subscription_plans')
                  ->cascadeOnDelete(); // or restrictOnDelete()
        });

        // 4. Drop old column if exists
        if (Schema::hasColumn('users', 'subscription_plan')) {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn('subscription_plan');
            });
        }
    }

    public function down(): void
    {
        // Optional rollback logic
    }
};
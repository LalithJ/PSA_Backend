<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the daily_searches entitlement to subscription_plans.
     *
     * daily_searches is the server-side daily anti-abuse/search-volume cap — the
     * maximum SEARCH OPERATIONS a user may perform in one UTC calendar day.
     * Independent from monthly_searches (search_limit) and max_results_per_query.
     * NOT a credit wallet.
     *
     * Seed values: Starter = 200, Pro = 800, Enterprise = 2,400.
     */
    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->unsignedInteger('daily_searches')->default(0)->after('search_limit');
        });

        DB::table('subscription_plans')->where('slug', 'starter')->update(['daily_searches' => 200]);
        DB::table('subscription_plans')->where('slug', 'pro')->update(['daily_searches' => 800]);
        DB::table('subscription_plans')->where('slug', 'enterprise')->update(['daily_searches' => 2400]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->dropColumn('daily_searches');
        });
    }
};

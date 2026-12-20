<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Add the per-plan AI generation monthly allowance.
     *
     * agent.md §27 said not to add a generation limit to subscription_plans,
     * but that was conditioned on "unless an existing commercial requirement
     * later specifically demands separate generation limits." That requirement
     * now exists: AI message generation gets its own credit system, separate
     * from the reveal credit wallet, with a per-plan default monthly allowance.
     *
     * Defaults: free=100, starter=300, business=500.
     */
    public function up(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->unsignedInteger('ai_gen_limit')->default(0)->after('search_limit');
        });

        // Seed the AI generation allowance for the existing plans.
        DB::table('subscription_plans')->where('slug', 'free')->update(['ai_gen_limit' => 100]);
        DB::table('subscription_plans')->where('slug', 'starter')->update(['ai_gen_limit' => 300]);
        DB::table('subscription_plans')->where('slug', 'business')->update(['ai_gen_limit' => 500]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->dropColumn('ai_gen_limit');
        });
    }
};

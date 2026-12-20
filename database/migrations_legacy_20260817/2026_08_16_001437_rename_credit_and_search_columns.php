<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * STAGE 1 of the frozen final naming vocabulary — rename credit/search columns.
 *
 * Renames the reveal/AI wallet and search-entitlement columns to a
 * wallet-scoped, unambiguous vocabulary. These are metadata-only RENAME COLUMN
 * operations: the columns are plain int/int-unsigned, NOT NULL, not indexed,
 * no FK/unique/generated/trigger/view/proc dependency (verified live), so no
 * index or constraint rebuild is required and no data is transformed.
 *
 * CHANGES:
 *   users                    monthly_credits      -> reveal_monthly_credits
 *   users                    topup_credits        -> reveal_topup_credits
 *   users                    ai_gen_monthly       -> ai_gen_monthly_credits
 *   users                    ai_gen_topup         -> ai_gen_topup_credits
 *   subscription_plans       monthly_credits      -> reveal_monthly_credits
 *   subscription_plans       search_limit         -> monthly_search_limit
 *   subscription_plans       daily_searches       -> daily_search_limit
 *
 * SIGNEDNESS: unchanged by design (rename only). ai_gen_* stay int unsigned;
 * reveal columns stay as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->renameColumn('monthly_credits', 'reveal_monthly_credits');
            $table->renameColumn('topup_credits', 'reveal_topup_credits');
            $table->renameColumn('ai_gen_monthly', 'ai_gen_monthly_credits');
            $table->renameColumn('ai_gen_topup', 'ai_gen_topup_credits');
        });

        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->renameColumn('monthly_credits', 'reveal_monthly_credits');
            $table->renameColumn('search_limit', 'monthly_search_limit');
            $table->renameColumn('daily_searches', 'daily_search_limit');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->renameColumn('reveal_monthly_credits', 'monthly_credits');
            $table->renameColumn('reveal_topup_credits', 'topup_credits');
            $table->renameColumn('ai_gen_monthly_credits', 'ai_gen_monthly');
            $table->renameColumn('ai_gen_topup_credits', 'ai_gen_topup');
        });

        Schema::table('subscription_plans', function (Blueprint $table) {
            $table->renameColumn('reveal_monthly_credits', 'monthly_credits');
            $table->renameColumn('monthly_search_limit', 'search_limit');
            $table->renameColumn('daily_search_limit', 'daily_searches');
        });
    }
};

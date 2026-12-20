<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add the user's AI generation credit wallet, mirroring the reveal credit
     * wallet (monthly_credits + topup_credits).
     *
     *  - ai_gen_monthly:    monthly allowance (= plan.ai_gen_limit), resets monthly.
     *  - ai_gen_topup:      never-resetting top-up pool for AI generations.
     *  - ai_gen_last_reset_at: tracks the last monthly reset (mirrors last_credit_reset_at).
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->unsignedInteger('ai_gen_monthly')->default(0)->after('topup_credits');
            $table->unsignedInteger('ai_gen_topup')->default(0)->after('ai_gen_monthly');
            $table->timestamp('ai_gen_last_reset_at')->nullable()->after('ai_gen_topup');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['ai_gen_last_reset_at', 'ai_gen_topup', 'ai_gen_monthly']);
        });
    }
};

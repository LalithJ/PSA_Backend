<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Extends credit_transactions.type with the AI generation credit system.
     *
     * The reveal credit system keeps its existing types:
     *     monthly, topup, reveal_deduction, refund
     *
     * The AI generation credit system adds its own parallel set:
     *     ai_monthly, ai_topup, ai_deduction, ai_refund
     *
     * 'generation_deduction' is renamed to 'ai_deduction' for consistency with
     * the AI-gen credit system (agent.md/§26 allowed renames done in a
     * backwards-compatible, additive way; existing values preserved).
     *
     * Uses the same raw ALTER pattern as the existing 2026_03_27_075235 and
     * 2026_08_09_210200 migrations for MySQL enum compatibility.
     */
    public function up(): void
    {
        // STRICT_TRANS_TABLES is ON, so MySQL rejects (not just warns on)
        // writes of an enum value that is not yet in the column definition.
        // Therefore we must grow the enum in stages, keeping the legacy
        // 'generation_deduction' value until its rows are safely renamed.

        // 1) Additive enum change: keep 'generation_deduction' AND add the new
        //    ai_* values. Existing rows are unchanged (no truncation).
        DB::statement(
            "ALTER TABLE credit_transactions MODIFY COLUMN type "
            . "ENUM('monthly', 'topup', 'reveal_deduction', 'generation_deduction', 'refund', "
            . "'ai_monthly', 'ai_topup', 'ai_deduction', 'ai_refund') NOT NULL"
        );

        // 2) Rename legacy rows now that 'ai_deduction' is a valid value.
        DB::table('credit_transactions')
            ->where('type', 'generation_deduction')
            ->update(['type' => 'ai_deduction']);

        // 3) Final enum: drop the now-unused 'generation_deduction'.
        DB::statement(
            "ALTER TABLE credit_transactions MODIFY COLUMN type "
            . "ENUM('monthly', 'topup', 'reveal_deduction', 'refund', "
            . "'ai_monthly', 'ai_topup', 'ai_deduction', 'ai_refund') NOT NULL"
        );
    }

    /**
     * Reverse the migrations.
     *
     * Reverts the enum back to the reveal-only set and renames ai_deduction
     * rows back to generation_deduction. NOTE: Reverting while other ai_* rows
     * (ai_monthly/ai_topup/ai_refund) are present would truncate those values,
     * mirroring the existing unimplemented down() behavior in the earlier
     * enum-change migrations. Do not run this with AI-gen records present.
     */
    public function down(): void
    {
        DB::table('credit_transactions')
            ->where('type', 'ai_deduction')
            ->update(['type' => 'generation_deduction']);

        DB::statement(
            "ALTER TABLE credit_transactions MODIFY COLUMN type "
            . "ENUM('monthly', 'topup', 'reveal_deduction', 'refund') NOT NULL"
        );
    }
};

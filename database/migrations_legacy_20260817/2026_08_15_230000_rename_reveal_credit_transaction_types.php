<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rename the REVEAL-wallet credit transaction types to a wallet-scoped
 * vocabulary so the ledger clearly distinguishes the two independent wallets:
 *
 *   BEFORE                    AFTER
 *   monthly        ->         reveal_monthly
 *   topup          ->         reveal_topup
 *   reveal_deduction          reveal_deduction   (unchanged)
 *   refund         ->         reveal_refund
 *   ai_monthly                 ai_monthly        (unchanged)
 *   ai_topup                   ai_topup          (unchanged)
 *   ai_deduction               ai_deduction      (unchanged)
 *   ai_refund                  ai_refund         (unchanged)
 *
 * Final enum (exactly 8 values):
 *   reveal_monthly, reveal_topup, reveal_deduction, reveal_refund,
 *   ai_monthly, ai_topup, ai_deduction, ai_refund
 *
 * DATA SAFETY: This is a PURE ledger-label rename. Wallet balances live in
 * users.monthly_credits / users.topup_credits / users.ai_gen_monthly /
 * users.ai_gen_topup — NOT in the credit_transactions.type enum. No code
 * computes balances from the type column, so renaming values has zero effect
 * on wallet accounting or deduction order. Existing ledger rows are only
 * relabelled (id, user, amount, timestamps, reference, description untouched).
 *
 * STRATEGY (safe enum change):
 *   1. Widen the enum to a superset containing BOTH old and new reveal values
 *      (additive, so every existing row stays valid).
 *   2. Rename existing rows old -> new (only the type value changes).
 *   3. Set the final 8-value enum once no old values remain.
 */
return new class extends Migration
{
    /** All values the superset enum must contain while migrating. */
    private const SUPERSET = [
        'monthly', 'topup', 'refund',
        'reveal_monthly', 'reveal_topup', 'reveal_deduction', 'reveal_refund',
        'ai_monthly', 'ai_topup', 'ai_deduction', 'ai_refund',
    ];

    /** Reveal-wallet mapping for existing rows (old => new). */
    private const RENAME = [
        'monthly' => 'reveal_monthly',
        'topup'   => 'reveal_topup',
        'refund'  => 'reveal_refund',
    ];

    private function enumSql(array $values): string
    {
        return 'ENUM(' . implode(', ', array_map(fn ($v) => "'" . $v . "'", $values)) . ') NOT NULL';
    }

    public function up(): void
    {
        // 1) Widen to the superset (additive -> all rows stay valid).
        DB::statement(
            'ALTER TABLE credit_transactions MODIFY COLUMN type ' . $this->enumSql(self::SUPERSET)
        );

        // 2) Rename existing reveal rows (only the type value changes).
        foreach (self::RENAME as $old => $new) {
            DB::table('credit_transactions')
                ->where('type', $old)
                ->update(['type' => $new]);
        }

        // 3) Final 8-value enum.
        DB::statement(
            'ALTER TABLE credit_transactions MODIFY COLUMN type ' . $this->enumSql([
                'reveal_monthly', 'reveal_topup', 'reveal_deduction', 'reveal_refund',
                'ai_monthly', 'ai_topup', 'ai_deduction', 'ai_refund',
            ])
        );
    }

    public function down(): void
    {
        // Mirror of up(): widen, rename back, restore the original 8-value enum.
        DB::statement(
            'ALTER TABLE credit_transactions MODIFY COLUMN type ' . $this->enumSql(self::SUPERSET)
        );

        foreach (self::RENAME as $old => $new) {
            DB::table('credit_transactions')
                ->where('type', $new)
                ->update(['type' => $old]);
        }

        DB::statement(
            'ALTER TABLE credit_transactions MODIFY COLUMN type ' . $this->enumSql([
                'monthly', 'topup', 'reveal_deduction', 'refund',
                'ai_monthly', 'ai_topup', 'ai_deduction', 'ai_refund',
            ])
        );
    }
};

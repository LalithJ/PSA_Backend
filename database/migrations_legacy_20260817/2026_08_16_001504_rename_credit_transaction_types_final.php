<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * STAGE 2 of the frozen final naming vocabulary — rename the 8 ledger enum
 * values to the wallet-scoped *_credit names.
 *
 *   reveal_monthly        -> reveal_monthly_credit
 *   reveal_topup          -> reveal_topup_credit
 *   reveal_deduction      -> reveal_credit_deduction
 *   reveal_refund         -> reveal_credit_refund
 *   ai_monthly            -> ai_gen_monthly_credit
 *   ai_topup              -> ai_gen_topup_credit
 *   ai_deduction          -> ai_gen_credit_deduction
 *   ai_refund             -> ai_gen_credit_refund
 *
 * Only `type` is changed. amount/user_id/reference_id/timestamps are preserved.
 * The meaning of `amount` is unchanged (positive = credit, negative = consumed).
 *
 * SAFE ENUM STRATEGY: widen to a 16-value superset holding BOTH old and new,
 * rename existing rows old -> new, then set the final 8-value enum. Reversible
 * via the mirror in down(). No historical-data preservation requirement applies,
 * but this preserves every row anyway by construction.
 */
return new class extends Migration
{
    /** Old => new mapping for existing rows. */
    private const RENAME = [
        'reveal_monthly'   => 'reveal_monthly_credit',
        'reveal_topup'     => 'reveal_topup_credit',
        'reveal_deduction' => 'reveal_credit_deduction',
        'reveal_refund'    => 'reveal_credit_refund',
        'ai_monthly'       => 'ai_gen_monthly_credit',
        'ai_topup'         => 'ai_gen_topup_credit',
        'ai_deduction'     => 'ai_gen_credit_deduction',
        'ai_refund'        => 'ai_gen_credit_refund',
    ];

    private const FINAL = [
        'reveal_monthly_credit',
        'reveal_topup_credit',
        'reveal_credit_deduction',
        'reveal_credit_refund',
        'ai_gen_monthly_credit',
        'ai_gen_topup_credit',
        'ai_gen_credit_deduction',
        'ai_gen_credit_refund',
    ];

    private const SUPERSET = [
        'reveal_monthly', 'reveal_topup', 'reveal_deduction', 'reveal_refund',
        'ai_monthly', 'ai_topup', 'ai_deduction', 'ai_refund',
        'reveal_monthly_credit', 'reveal_topup_credit', 'reveal_credit_deduction', 'reveal_credit_refund',
        'ai_gen_monthly_credit', 'ai_gen_topup_credit', 'ai_gen_credit_deduction', 'ai_gen_credit_refund',
    ];

    private function enumSql(array $values): string
    {
        return 'ENUM(' . implode(', ', array_map(fn ($v) => "'" . $v . "'", $values)) . ') NOT NULL';
    }

    public function up(): void
    {
        DB::statement('ALTER TABLE credit_transactions MODIFY COLUMN type ' . $this->enumSql(self::SUPERSET));

        foreach (self::RENAME as $old => $new) {
            DB::table('credit_transactions')->where('type', $old)->update(['type' => $new]);
        }

        DB::statement('ALTER TABLE credit_transactions MODIFY COLUMN type ' . $this->enumSql(self::FINAL));
    }

    public function down(): void
    {
        DB::statement('ALTER TABLE credit_transactions MODIFY COLUMN type ' . $this->enumSql(self::SUPERSET));

        foreach (self::RENAME as $old => $new) {
            DB::table('credit_transactions')->where('type', $new)->update(['type' => $old]);
        }

        DB::statement('ALTER TABLE credit_transactions MODIFY COLUMN type ' . $this->enumSql([
            'reveal_monthly', 'reveal_topup', 'reveal_deduction', 'reveal_refund',
            'ai_monthly', 'ai_topup', 'ai_deduction', 'ai_refund',
        ]));
    }
};

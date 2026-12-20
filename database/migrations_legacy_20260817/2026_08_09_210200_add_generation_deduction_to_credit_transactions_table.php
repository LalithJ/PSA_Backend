<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Adds the AI message generation expense type to credit_transactions.
     * Backwards-compatible: existing values ('monthly', 'topup',
     * 'reveal_deduction', 'refund') are preserved, only 'generation_deduction'
     * is added. Uses the same raw ALTER pattern as
     * 2026_03_27_075235 for MySQL enum compatibility.
     */
    public function up(): void
    {
        DB::statement(
            "ALTER TABLE credit_transactions MODIFY COLUMN type "
            . "ENUM('monthly', 'topup', 'reveal_deduction', 'generation_deduction', 'refund') NOT NULL"
        );
    }

    /**
     * Reverse the migrations.
     *
     * NOTE: Reverting an enum change on a column that already contains
     * 'generation_deduction' rows would truncate those values. This mirrors the
     * existing (unimplemented) down() in 2026_03_27_075235; do not run it with
     * generation records present.
     */
    public function down(): void
    {
        DB::statement(
            "ALTER TABLE credit_transactions MODIFY COLUMN type "
            . "ENUM('monthly', 'topup', 'reveal_deduction', 'refund') NOT NULL"
        );
    }
};

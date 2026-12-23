<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * One-time cleanup: delete the retired top-up packages (item p).
 *
 * The final catalog (item n) is the 7 packages in TopupPackageSeeder; the
 * seeder deactivated the old six and kept them. This migration removes the
 * four rows that are not part of the final catalog at all:
 *
 *   (reveal, 10), (reveal, 200), (ai_gen, 50), (ai_gen, 500)
 *
 * Only rows matching those (wallet, credits) pairs AND is_active = 0 are
 * deleted, so an accidentally re-activated row is left for manual review and
 * the seven final packages are never touched. Idempotent: absent rows are a
 * no-op (safe to re-run).
 */
return new class extends Migration
{
    /** @var array<int, array{0: string, 1: int}> */
    private const RETIRED = [
        ['reveal', 10],
        ['reveal', 200],
        ['ai_gen', 50],
        ['ai_gen', 500],
    ];

    public function up(): void
    {
        foreach (self::RETIRED as [$wallet, $credits]) {
            DB::table('topup_packages')
                ->where('wallet', $wallet)
                ->where('credits', $credits)
                ->where('is_active', false)
                ->delete();
        }
    }

    public function down(): void
    {
        // One-time cleanup: the retired rows are intentionally not restored.
    }
};

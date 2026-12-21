<?php

namespace App\Services;

use App\Models\CreditTransaction;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Concurrency-safe credit consumption for the AI generation credit system.
 *
 * This is the AI-gen counterpart to CreditService (which handles the reveal
 * credit wallet). It mirrors the reveal mechanism exactly — lockForUpdate,
 * deduct monthly-first-then-topup, and a single credit_transactions ledger row —
 * but operates on the AI-gen wallet (ai_gen_monthly_credits + ai_gen_topup_credits) and writes
 * ai_* transaction types.
 *
 * The two systems are independent balances but share the same
 * credit_transactions parent table, distinguished by type.
 *
 * Deduction order (matches the reveal system):
 *     1. ai_gen_monthly_credits
 *     2. ai_gen_topup_credits
 */
class AiGenCreditService
{
    /**
     * Cost, in credits, of one AI message generation (or refinement).
     *
     * Defined once here so the price can be changed in a single place.
     */
    public const GENERATION_COST = 1;

    /**
     * Total available AI generation credits for a user.
     */
    public function availableCredits(int $userId): int
    {
        $user = User::find($userId);

        return $user ? ($user->ai_gen_monthly_credits + $user->ai_gen_topup_credits) : 0;
    }

    /**
     * Charge AI generation credits to a user inside an existing DB transaction.
     *
     * MUST be called from within a DB::transaction. Locks the user row, checks
     * available AI credits, deducts (ai_gen_monthly_credits first, then ai_gen_topup_credits),
     * and records the CreditTransaction with an ai_* type.
     *
     * @param  int     $userId
     * @param  int     $cost
     * @param  string  $type        Must be a valid credit_transactions.type value (ai_*).
     * @param  string  $description Human-readable description for the ledger row.
     * @param  string|null $referenceId Optional reference (GeneratedMessage ID, etc).
     * @return CreditTransaction
     *
     * @throws RuntimeException When the user has insufficient AI generation credits.
     */
    public function charge(int $userId, int $cost, string $type, string $description, ?string $referenceId = null): CreditTransaction
    {
        // Lock the user row to prevent concurrent double-spend.
        $user = User::where('id', $userId)
            ->lockForUpdate()
            ->first();

        if (!$user) {
            throw new RuntimeException('User not found.');
        }

        $available = $user->ai_gen_monthly_credits + $user->ai_gen_topup_credits;

        if ($available < $cost) {
            throw new \App\Exceptions\InsufficientAiGenCreditsException('Insufficient AI generation credits.');
        }

        // Deduct ai_gen_monthly_credits first, then fall back to ai_gen_topup_credits.
        if ($user->ai_gen_monthly_credits >= $cost) {
            $user->decrement('ai_gen_monthly_credits', $cost);
        } else {
            $remaining = $cost - $user->ai_gen_monthly_credits;

            $user->update([
                'ai_gen_monthly_credits' => 0,
                'ai_gen_topup_credits' => max(0, $user->ai_gen_topup_credits - $remaining),
            ]);
        }

        return CreditTransaction::create([
            'user_id' => $user->id,
            'amount' => -$cost,
            'type' => $type,
            'description' => $description,
            'reference_id' => $referenceId,
        ]);
    }
}

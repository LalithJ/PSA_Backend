<?php

namespace App\Services;

use App\Models\CreditTransaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Shared, concurrency-safe credit consumption for the REVEAL credit wallet.
 *
 * Extracted from the existing contact-reveal deduction logic so that every
 * reveal credit-consuming operation uses one identical, lock-safe mechanism.
 * Reveal behavior is intentionally preserved byte-for-byte.
 *
 * (AI generation has its own parallel wallet and service: AiGenCreditService.)
 *
 * The deduction order matches the existing application:
 *     1. reveal_monthly_credits
 *     2. reveal_topup_credits
 */
class CreditService
{
    /**
     * Cost of a reveal deduction. Reveal's cost is passed through this service
     * (the AI generation cost lives in AiGenCreditService::GENERATION_COST).
     */
    public const REVEAL_COST = 1;

    /**
     * Total available credits for a user.
     */
    public function availableCredits(int $userId): int
    {
        $user = User::find($userId);

        return $user ? ($user->reveal_monthly_credits + $user->reveal_topup_credits) : 0;
    }

    /**
     * Charge credits to a user inside an existing DB transaction.
     *
     * MUST be called from within a DB::transaction. Locks the user row, checks
     * available credits, deducts (monthly first, then topup), and records the
     * CreditTransaction.
     *
     * @param  int     $userId
     * @param  int     $cost
     * @param  string  $type        Must be a valid credit_transactions.type value.
     * @param  string  $description Human-readable description for the ledger row.
     * @param  string|null $referenceId Optional reference (Person ID, GeneratedMessage ID, etc).
     * @return CreditTransaction
     *
     * @throws RuntimeException When the user has insufficient credits.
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

        $available = $user->reveal_monthly_credits + $user->reveal_topup_credits;

        if ($available < $cost) {
            throw new RuntimeException('Insufficient reveal credits.');
        }

        // Deduct monthly first, then fall back to topup.
        if ($user->reveal_monthly_credits >= $cost) {
            $user->decrement('reveal_monthly_credits', $cost);
        } else {
            $remaining = $cost - $user->reveal_monthly_credits;

            $user->update([
                'reveal_monthly_credits' => 0,
                'reveal_topup_credits' => max(0, $user->reveal_topup_credits - $remaining),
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

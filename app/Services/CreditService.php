<?php

namespace App\Services;

use App\Exceptions\InsufficientRevealCreditsException;
use App\Models\CreditHold;
use App\Models\CreditTransaction;
use App\Models\User;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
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
            throw new InsufficientRevealCreditsException('Insufficient reveal credits.');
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

    /**
     * Two-phase reservation: reserve `cost` credits for a background job.
     *
     * MUST be called from within a DB::transaction. The credits leave the
     * wallet immediately (monthly first, then topup) and a ledger
     * `reveal_credit_deduction` row is written, so the user cannot start more
     * jobs than they can pay for. The hold is later either captured (kept, the
     * reveal is finalized) or released (refunded to the SAME wallet).
     *
     * `cost` must be payable from a single wallet (today always 1).
     *
     * @throws RuntimeException When the user has insufficient credits.
     */
    public function hold(
        int $userId,
        int $cost,
        string $description,
        ?string $referenceId = null,
        ?Model $holdable = null,
        ?Carbon $expiresAt = null,
        string $wallet = 'reveal',
        ?string $ledgerType = null,
    ): CreditHold {
        if (! in_array($wallet, ['reveal', 'ai_gen'], true)) {
            throw new \InvalidArgumentException("CreditService::hold() supports wallets 'reveal' and 'ai_gen', got '{$wallet}'.");
        }

        $ledgerType ??= $wallet === 'ai_gen' ? 'ai_gen_credit_deduction' : 'reveal_credit_deduction';
        [$monthlyCol, $topupCol] = $wallet === 'ai_gen'
            ? ['ai_gen_monthly_credits', 'ai_gen_topup_credits']
            : ['reveal_monthly_credits', 'reveal_topup_credits'];

        $user = User::where('id', $userId)
            ->lockForUpdate()
            ->first();

        if (! $user) {
            throw new RuntimeException('User not found.');
        }

        $available = $user->{$monthlyCol} + $user->{$topupCol};

        if ($available < $cost) {
            throw new InsufficientRevealCreditsException('Insufficient reveal credits.');
        }

        // U7: a hold must be covered by a single wallet (monthly or topup) so
        // releaseHold() can refund to exactly the wallet that paid.
        if ($user->{$monthlyCol} >= $cost) {
            $source = 'monthly';
            $user->decrement($monthlyCol, $cost);
        } elseif ($user->{$topupCol} >= $cost) {
            $source = 'topup';
            $user->decrement($topupCol, $cost);
        } else {
            throw new RuntimeException('Credit hold cost must be covered by one wallet (monthly or topup).');
        }

        $transaction = CreditTransaction::create([
            'user_id' => $user->id,
            'amount' => -$cost,
            'type' => $ledgerType,
            'description' => $description,
            'reference_id' => $referenceId,
        ]);

        return CreditHold::create([
            'user_id' => $user->id,
            'wallet' => $wallet,
            'source' => $source,
            'amount' => $cost,
            'status' => CreditHold::STATUS_HELD,
            'holdable_type' => $holdable ? $holdable::class : '',
            'holdable_id' => $holdable ? $holdable->getKey() : 0,
            'reference_id' => $referenceId,
            'description' => $description,
            'credit_transaction_id' => $transaction->id,
            'expires_at' => $expiresAt,
        ]);
    }

    /**
     * Capture a held reservation (keep the credits; no wallet movement, the
     * original deduction stands). Idempotent: a hold that is not `held` is
     * left untouched.
     */
    public function captureHold(CreditHold $hold): bool
    {
        $locked = CreditHold::whereKey($hold->id)->lockForUpdate()->first();

        if (! $locked || $locked->status !== CreditHold::STATUS_HELD) {
            return false;
        }

        $locked->update([
            'status' => CreditHold::STATUS_CAPTURED,
            'captured_at' => now(),
        ]);

        return true;
    }

    /**
     * Release a held reservation: refund the amount to the SAME wallet it was
     * taken from and write the ledger `reveal_credit_refund` row. Idempotent:
     * a hold that is not `held` is left untouched.
     */
    public function releaseHold(CreditHold $hold, string $reason): ?CreditTransaction
    {
        $locked = CreditHold::whereKey($hold->id)->lockForUpdate()->first();

        if (! $locked || $locked->status !== CreditHold::STATUS_HELD) {
            return null;
        }

        $user = User::where('id', $locked->user_id)->lockForUpdate()->first();

        if (! $user) {
            // The account row is gone (orphaned hold). There is no wallet to
            // refund and no user to attach a ledger row to, so close the hold
            // without writing a refund row — otherwise every reconciler tick
            // retries and hits the FK constraint forever.
            \Illuminate\Support\Facades\Log::warning('credit hold released without user row', [
                'hold_id' => $locked->id,
                'user_id' => $locked->user_id,
                'amount' => $locked->amount,
                'reason' => $reason,
            ]);

            $locked->update([
                'status' => CreditHold::STATUS_RELEASED,
                'released_at' => now(),
            ]);

            return null;
        }

        $isAi = $locked->wallet === 'ai_gen';

        if ($locked->source === 'monthly') {
            $user->increment($isAi ? 'ai_gen_monthly_credits' : 'reveal_monthly_credits', $locked->amount);
        } else {
            $user->increment($isAi ? 'ai_gen_topup_credits' : 'reveal_topup_credits', $locked->amount);
        }

        $transaction = CreditTransaction::create([
            'user_id' => $locked->user_id,
            'amount' => $locked->amount,
            'type' => $isAi ? 'ai_gen_credit_refund' : 'reveal_credit_refund',
            'description' => $reason,
            'reference_id' => $locked->reference_id,
        ]);

        $locked->update([
            'status' => CreditHold::STATUS_RELEASED,
            'released_at' => now(),
            'release_transaction_id' => $transaction->id,
        ]);

        return $transaction;
    }
}

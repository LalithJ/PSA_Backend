<?php

namespace App\Console\Commands;

use App\Models\CreditHold;
use App\Models\GeneratedMessage;
use App\Models\User;
use App\Services\CreditService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Releases expired AI-generation credit holds.
 *
 * MessageGenerationService reserves one AI credit (credit_holds, wallet
 * `ai_gen`) BEFORE the provider call and captures it when the message is
 * saved. A request that dies between those two points (crash, timeout,
 * killed worker) leaves the hold `held` forever: the credit is deducted and
 * never returned. This command refunds those holds once their TTL passed.
 *
 * Safe to run every minute:
 *  - only `held` holds with `expires_at < now()` are considered;
 *  - a hold linked to an existing GeneratedMessage is never released;
 *  - the user row + hold row are locked (same order as the generation path);
 *  - releaseHold() re-checks the status under the lock, so a second run (or a
 *    concurrent capture) is a no-op (idempotent);
 *  - one failing hold does not block the rest of the batch.
 */
class ReleaseExpiredAiHolds extends Command
{
    protected $signature = 'ai-holds:release-expired {--limit=200}';

    protected $description = 'Release expired AI-generation credit holds (refund the same wallet)';

    public function handle(CreditService $credits): int
    {
        $limit = max(1, (int) $this->option('limit'));

        $holds = CreditHold::query()
            ->where('wallet', 'ai_gen')
            ->where('status', CreditHold::STATUS_HELD)
            ->whereNotNull('expires_at')
            ->where('expires_at', '<', now())
            ->orderBy('id')
            ->limit($limit)
            ->get();

        foreach ($holds as $hold) {
            try {
                DB::transaction(function () use ($hold, $credits) {
                    $this->releaseOne($hold, $credits);
                });
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return self::SUCCESS;
    }

    private function releaseOne(CreditHold $hold, CreditService $credits): void
    {
        // Lock order matches MessageGenerationService: user row, then hold row.
        User::whereKey($hold->user_id)->lockForUpdate()->first();

        $locked = CreditHold::whereKey($hold->id)->lockForUpdate()->first();

        if (! $locked || $locked->status !== CreditHold::STATUS_HELD) {
            return;
        }

        if (! $locked->expires_at || $locked->expires_at->gte(now())) {
            return;
        }

        // A hold that already produced a message must never be refunded.
        if ($this->hasCompletedMessage($locked)) {
            return;
        }

        $credits->releaseHold($locked, 'Refund: AI generation timed out');
    }

    private function hasCompletedMessage(CreditHold $hold): bool
    {
        if ($hold->holdable_type === GeneratedMessage::class && $hold->holdable_id) {
            if (GeneratedMessage::find($hold->holdable_id)) {
                return true;
            }
        }

        if ($hold->credit_transaction_id) {
            return GeneratedMessage::where('credit_transaction_id', $hold->credit_transaction_id)->exists();
        }

        return false;
    }
}

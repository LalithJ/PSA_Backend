<?php

namespace App\Console\Commands;

use App\Models\CreditHold;
use App\Models\EmailScraperJob;
use App\Models\Person;
use App\Models\RevealedContact;
use App\Models\User;
use App\Services\ContactRevealService;
use App\Services\CreditService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Server-side finalizer for the email/phone reveal holds.
 *
 * The enrichment worker (external `email_scraper.py`) polls email_scraper_jobs
 * directly in the database and marks them `completed` (it wrote people.email /
 * people.phone) or `failed`. It knows nothing about credits. This reconciler
 * closes the two-phase reveal without needing a browser:
 *
 *   job completed + value present  -> capture the hold + write the reveal rows
 *   job failed / empty / no value  -> release the hold (refund, same wallet)
 *   hold past expires_at, job open -> mark job failed (timeout) + release
 *   reveal already exists          -> release (never double-charge)
 *
 * Idempotent: every step runs under the user row lock + the hold row lock and
 * only acts on holds still in `held` status.
 */
class ReconcileEmailScraperJobs extends Command
{
    protected $signature = 'email-scraper:reconcile {--limit=200}';

    protected $description = 'Capture or release reveal credit holds for finished email-scraper jobs';

    public function handle(CreditService $credits, ContactRevealService $reveal): int
    {
        $limit = max(1, (int) $this->option('limit'));

        // R3: terminal jobs (completed / failed) and expired holds first, so a
        // stream of fresh pending/processing holds cannot starve them.
        $holds = CreditHold::query()
            ->where('credit_holds.wallet', 'reveal')
            ->where('credit_holds.status', CreditHold::STATUS_HELD)
            ->where('credit_holds.holdable_type', EmailScraperJob::class)
            ->leftJoin('email_scraper_jobs', 'email_scraper_jobs.id', '=', 'credit_holds.holdable_id')
            ->orderByRaw("CASE
                WHEN email_scraper_jobs.status IN ('completed', 'failed') THEN 0
                WHEN credit_holds.expires_at IS NOT NULL AND credit_holds.expires_at < ? THEN 0
                WHEN email_scraper_jobs.status IS NULL THEN 1
                ELSE 2 END", [now()])
            ->orderBy('credit_holds.id')
            ->limit($limit)
            ->select('credit_holds.*')
            ->get();

        foreach ($holds as $hold) {
            // R3: one bad hold must not block the rest of the batch.
            try {
                DB::transaction(function () use ($hold, $credits, $reveal) {
                    $this->reconcileOne($hold, $credits, $reveal);
                });
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return self::SUCCESS;
    }

    private function reconcileOne(CreditHold $hold, CreditService $credits, ContactRevealService $reveal): void
    {
        // Lock order matches ContactRevealController::processReveal: user row
        // first, then the hold row (prevents deadlocks with the finalize path).
        User::whereKey($hold->user_id)->lockForUpdate()->first();

        $locked = CreditHold::whereKey($hold->id)->lockForUpdate()->first();

        if (! $locked || $locked->status !== CreditHold::STATUS_HELD) {
            return;
        }

        $job = EmailScraperJob::find($locked->holdable_id);

        if (! $job) {
            $credits->releaseHold($locked, 'Refund: enrichment job missing');

            return;
        }

        $params = is_array($job->search_params) ? $job->search_params : (json_decode((string) $job->search_params, true) ?: []);
        $personId = $params['person_id'] ?? null;
        $type = (string) $job->match_type;
        $person = $personId ? Person::find($personId) : null;

        if ($job->status === 'completed') {
            if (! $person || ! in_array($type, ['email', 'phone'], true) || ! $reveal->hasContactValue($person, $type)) {
                $credits->releaseHold($locked, 'Refund: enrichment returned no value');

                return;
            }

            $already = RevealedContact::where('user_id', $locked->user_id)
                ->where('person_id', $person->id)
                ->where('type', $type)
                ->exists();

            if ($already) {
                $credits->releaseHold($locked, 'Refund: contact already revealed');

                return;
            }

            $credits->captureHold($locked);
            $reveal->createRevealRecords(
                $locked->user_id,
                $person,
                $type,
                $locked->credit_transaction_id ? (int) $locked->credit_transaction_id : null,
            );

            return;
        }

        if ($job->status === 'failed') {
            $credits->releaseHold($locked, 'Refund: enrichment failed');

            return;
        }

        if ($locked->expires_at && $locked->expires_at->lt(now())) {
            if (in_array($job->status, ['pending', 'processing'], true)) {
                $job->update([
                    'status' => 'failed',
                    'progress' => 100,
                    'error_message' => 'timed out waiting for enrichment',
                ]);
            }

            $credits->releaseHold($locked, 'Refund: enrichment timed out');
        }
    }
}

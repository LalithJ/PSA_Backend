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
use Illuminate\Support\Carbon;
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

        try {
            $this->logCompletedAfterRelease();
        } catch (\Throwable $e) {
            // Best-effort visibility scan: a cache/query failure must never
            // abort the reconcile run.
            report($e);
        }

        return self::SUCCESS;
    }

    /**
     * A job that finished AFTER its hold was released (queued past the TTL) is
     * dropped by reconcileOne (no held hold left). Surface it once instead of
     * losing it silently.
     */
    private function logCompletedAfterRelease(): void
    {
        $rows = DB::table('email_scraper_jobs as j')
            ->join('credit_holds as h', function ($join) {
                $join->on('h.holdable_id', '=', 'j.id')
                    ->where('h.holdable_type', EmailScraperJob::class)
                    ->where('h.wallet', 'reveal')
                    ->where('h.status', CreditHold::STATUS_RELEASED);
            })
            ->where('j.status', 'completed')
            ->whereNotNull('j.completed_at')
            ->whereColumn('j.completed_at', '>', 'h.released_at')
            ->where('j.completed_at', '>', now()->subDay())
            ->orderByDesc('j.id')
            ->limit(50)
            ->get(['j.id', 'j.job_uuid', 'j.user_id', 'h.released_at', 'j.completed_at']);

        foreach ($rows as $row) {
            // One log line per job (the reconciler runs every minute).
            if (! \Illuminate\Support\Facades\Cache::add('reveal:completed_after_release:' . $row->id, 1, now()->addDays(30))) {
                continue;
            }

            \Illuminate\Support\Facades\Log::warning('reveal job completed after hold release', [
                'job_id' => $row->id,
                'job_uuid' => $row->job_uuid,
                'user_id' => $row->user_id,
                'released_at' => (string) $row->released_at,
                'completed_at' => (string) $row->completed_at,
            ]);
        }
    }

    /**
     * When does this job's hold time out?
     *  - pending  : the queued TTL stored on the hold (expires_at).
     *  - processing: running lease — 10 min since the job row was last touched
     *    (started_at, stamped on first observation, or a worker heartbeat).
     */
    private function deadlineFor(EmailScraperJob $job, CreditHold $hold): ?Carbon
    {
        if ($job->status === 'processing') {
            if ($job->started_at === null) {
                // First time we see it running: start the lease now.
                $job->started_at = now();
                $job->save();
            }

            $last = $job->started_at;
            if ($job->updated_at && $job->updated_at->gt($last)) {
                $last = $job->updated_at;
            }

            return $last->copy()->addMinutes((int) config('credits.reveal_hold_running_lease_minutes', 10));
        }

        return $hold->expires_at;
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

        if (in_array($job->status, ['pending', 'processing'], true)) {
            $deadline = $this->deadlineFor($job, $locked);

            if ($deadline && $deadline->lt(now())) {
                $job->update([
                    'status' => 'failed',
                    'progress' => 100,
                    'error_message' => 'timed out waiting for enrichment',
                ]);

                $credits->releaseHold($locked, 'Refund: enrichment timed out');
            }
        }
    }
}

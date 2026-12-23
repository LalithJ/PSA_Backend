<?php

namespace App\Services\SearchJobs;

use App\Models\SearchJob;
use App\Models\SearchProviderAttempt;
use App\Services\PromotedDataImporter;
use Illuminate\Support\Facades\DB;

/**
 * SearchJobRunner: drives an in-flight search_job to a native terminal state.
 *
 * Responsibilities (mirrors the scraper's native lifecycle; Laravel introduces
 * NO scraper retry/timeout):
 *   - poll the (single) provider attempt,
 *   - on scraper `completed` -> fetch /results -> import promoted_data into
 *     people via PromotedDataImporter -> ack the job (job-scoped download),
 *   - map the outcome: imported>=1 -> succeeded; completed but none -> no_results;
 *     scraper failed -> failed,
 *   - finalize the search_job, and on terminal release its active_fingerprint
 *     (NULL) so an equivalent later search may run (DB UNIQUE slot frees).
 *
 * The response of the runner is intentionally side-effect driven so it can be
 * run by a scheduler/queue tick and unit-tested with fakes.
 */
class SearchJobRunner
{
    protected SearchProviderContract $provider;
    protected PromotedDataImporter $importer;

    public function __construct(
        ?SearchProviderContract $provider = null,
        ?PromotedDataImporter $importer = null,
    ) {
        // Default provider = the Python provider service (7a); see config/searchjobs.php.
        $this->provider = $provider ?? app(config('searchjobs.provider_client'));
        $this->importer = $importer ?? new PromotedDataImporter();
    }

    /**
     * Process one job (by uuid). Returns an outcome array for tests/logging.
     *
     * Kept for the fast 10s reconciler tick and as the entry point used by both
     * that tick and the poll-triggered finalize (see finalizeIfReady). It is
     * intentionally cheap when a job is still pending/processing (only a provider
     * status call + progress copy) and only performs the heavier
     * download/import/ack work exactly once, when the provider reports completed.
     */
    public function runJob(string $searchJobUuid): array
    {
        /** @var SearchJob|null $job */
        $job = SearchJob::query()->where('uuid', $searchJobUuid)->first();
        if (! $job) {
            return ['uuid' => $searchJobUuid, 'status' => 'not_found'];
        }
        if ($job->isTerminal()) {
            return ['uuid' => $searchJobUuid, 'status' => $job->status, 'already' => true];
        }

        [$ref, $attempt] = $this->referenceAndAttempt($job);
        if (! $ref) {
            return $this->handleMissingReference($job, $attempt);
        }

        return $this->advanceOrFinalize($job, $attempt, $ref);
    }

    /**
     * P4: a brand-new job may not have its provider_reference yet while
     * provider->start() is still in flight (the attempt row is written before
     * the HTTP call returns). Give it a grace window instead of failing it
     * immediately; past the grace window fail the job AND its attempt under a
     * short row lock (re-checking terminal + null ref).
     */
    protected function handleMissingReference(SearchJob $job, ?SearchProviderAttempt $attempt): array
    {
        $grace = (int) config('searchjobs.provider_service_timeout', 15) + 30;
        $ageBase = $job->started_at ?? $job->created_at;

        if ($ageBase && $ageBase->copy()->addSeconds($grace)->isFuture()) {
            return ['uuid' => $job->uuid, 'status' => $job->status, 'note' => 'awaiting_provider_ref'];
        }

        $failed = DB::transaction(function () use ($job) {
            /** @var SearchJob|null $locked */
            $locked = SearchJob::query()->where('uuid', $job->uuid)->lockForUpdate()->first();

            if (! $locked || $locked->isTerminal()) {
                return false;
            }

            $latest = $locked->attempts()->reorder('sequence', 'desc')->first();

            if ($latest?->provider_reference) {
                return false;
            }

            $this->finish($locked, SearchJob::STATUS_FAILED, 'No provider reference recorded');

            $latest?->update([
                'status' => 'failed',
                'outcome' => 'failed',
                'error_message' => 'No provider reference recorded',
                'completed_at' => now(),
            ]);

            return true;
        });

        if (! $failed) {
            $job->refresh();

            return ['uuid' => $job->uuid, 'status' => $job->status, 'note' => 'awaiting_provider_ref'];
        }

        return ['uuid' => $job->uuid, 'status' => SearchJob::STATUS_FAILED, 'error' => 'no_provider_ref'];
    }

    /**
     * P5: fence an in-flight job whose age exceeds stale_job_age_seconds
     * (when > 0). Fails the job and its latest attempt and releases the
     * active_fingerprint (via finish()).
     */
    protected function failIfStale(SearchJob $job, ?SearchProviderAttempt $attempt): ?array
    {
        $staleAge = (int) config('searchjobs.stale_job_age_seconds', 0);

        if ($staleAge <= 0) {
            return null;
        }

        $ageBase = $job->started_at ?? $job->created_at;

        if (! $ageBase || ! $ageBase->copy()->addSeconds($staleAge)->isPast()) {
            return null;
        }

        $failed = DB::transaction(function () use ($job) {
            /** @var SearchJob|null $locked */
            $locked = SearchJob::query()->where('uuid', $job->uuid)->lockForUpdate()->first();

            if (! $locked || $locked->isTerminal()) {
                return false;
            }

            $this->finish($locked, SearchJob::STATUS_FAILED, 'Search job timed out');

            $latest = $locked->attempts()->reorder('sequence', 'desc')->first();
            $latest?->update([
                'status' => 'failed',
                'outcome' => 'failed',
                'error_message' => 'Search job timed out',
                'completed_at' => now(),
            ]);

            return true;
        });

        if (! $failed) {
            $job->refresh();

            return ['uuid' => $job->uuid, 'status' => $job->status];
        }

        return ['uuid' => $job->uuid, 'status' => SearchJob::STATUS_FAILED, 'error' => 'stale_job'];
    }

    /**
     * Lazy finalize helper for the user-facing poll path.
     *
     * When the browser polls a job's status and the provider is already native
     * "completed", promote into people + ack + finalize RIGHT NOW rather than
     * waiting for the next 10s reconciler tick — collapsing final-result latency
     * to roughly the poll cadence (seconds), not a scheduler interval.
     *
     * Idempotent: if already terminal it no-ops (terminal state is never
     * double-imported; PromotedDataImporter is itself idempotent). If the job has
     * no provider reference yet it simply returns the current (non-terminal)
     * state — the reconciler path owns the no-ref -> failed transition.
     *
     * @return array outcome (mirrors runJob shape)
     */
    public function finalizeIfReady(string $searchJobUuid): array
    {
        $out = $this->runJob($searchJobUuid);
        // runJob may have terminal-failed a job that only lacked a ref; that is
        // acceptable on the poll path too. Otherwise reflect it as-is.
        return $out;
    }

    /**
     * Resolve the single provider attempt + its provider reference for a job.
     */
    protected function referenceAndAttempt(SearchJob $job): array
    {
        // attempts() is ordered by sequence ASC; poll the NEWEST attempt (F5).
        // reorder() drops the relation's default ASC ordering.
        $attempt = $job->attempts()->reorder('sequence', 'desc')->first();
        return [$attempt?->provider_reference, $attempt];
    }

    /**
     * Core per-job advance: copy native progress for non-terminal states, and
     * finalize (import+ack) exactly when the provider reports native completed.
     * Shared by the reconciler tick and the lazy finalize paths.
     */
    protected function advanceOrFinalize(SearchJob $job, ?SearchProviderAttempt $attempt, string $ref): array
    {
        $stale = $this->failIfStale($job, $attempt);

        if ($stale !== null) {
            return $stale;
        }

        try {
            $status = $this->provider->status($ref);
        } catch (ProviderJobNotFoundException $e) {
            $this->finish($job, SearchJob::STATUS_FAILED, 'Provider job not found');
            $attempt?->update([
                'status' => 'failed',
                'outcome' => 'failed',
                'error_message' => 'Provider job not found',
                'completed_at' => now(),
            ]);
            return ['uuid' => $job->uuid, 'status' => SearchJob::STATUS_FAILED,
                'error' => 'provider_job_not_found'];
        } catch (\Throwable $e) {
            // Provider unreachable/timeout is a per-provider safety trip; we keep
            // the job running (not Laravel retry) — a later tick may see the real
            // terminal. Stale fences are handled by the reconciler.
            return ['uuid' => $job->uuid, 'status' => $job->status, 'note' => 'provider_unavailable'];
        }

        $state = $status['state'] ?? 'pending';

        if ($state === 'completed') {
            return $this->consumeCompleted($job, $attempt, $ref);
        }

        if (in_array($state, ['failed', 'permenantly_failed'], true)) {
            $this->finish($job, SearchJob::STATUS_FAILED, $status['error'] ?? 'provider failed');
            $attempt?->update([
                'status' => 'failed',
                'outcome' => 'failed',
                'error_message' => $status['error'] ?? 'provider failed',
                'completed_at' => now(),
            ]);
            return ['uuid' => $job->uuid, 'status' => SearchJob::STATUS_FAILED];
        }

        // still pending/processing: sync native progress, keep running
        $job->progress = (int) ($status['progress'] ?? $job->progress);
        $job->save();

        return ['uuid' => $job->uuid, 'status' => $job->status, 'progress' => $job->progress];
    }

    /**
     * The scraper completed this job: download, import, ack, finalize.
     *
     * Provider HTTP calls happen OUTSIDE the DB transaction/lock so a slow
     * provider (up to the 30s timeout) cannot hold a row lock and starve the
     * connection pool (H3):
     *   1. fetch results (HTTP),
     *   2. short transaction: lock the job row, re-check terminal, import, finalize,
     *   3. ack (HTTP).
     *
     * Overlap-safe: serialized on the per-row lock in step 2 so only ONE
     * finalizer imports; a racer that fetches concurrently re-checks inside the
     * lock, sees the job already terminal, and no-ops. The importer is
     * additionally idempotent as a backstop.
     */
    protected function consumeCompleted(SearchJob $job, ?SearchProviderAttempt $attempt, string $ref): array
    {
        // 1. Fetch results without holding any DB lock.
        try {
            $records = $this->provider->results($ref);
        } catch (ProviderJobNotFoundException $e) {
            // The provider job is definitively gone -> TERMINAL failure (mirrors the
            // status() 404 path); do NOT leave it running.
            return $this->finalizeFailure($job, 'Provider job not found (results)', 'provider_job_not_found');
        } catch (ProviderResultsNotReadyException $e) {
            // 409 not_ready: retryable. Keep the job running (fingerprint intact)
            // so a later tick can fetch the results; never finalize as no_results.
            return ['uuid' => $job->uuid, 'status' => $job->status, 'note' => 'results_not_ready'];
        } catch (\Throwable $e) {
            // results fetch failed -> leave running (not a retry, a later tick)
            return ['uuid' => $job->uuid, 'status' => $job->status, 'note' => 'results_unavailable'];
        }

        // 2. Short transaction: lock, re-check terminal, import, finalize.
        $outcome = DB::transaction(function () use ($job, $attempt, $records) {
            $locked = SearchJob::query()
                ->lockForUpdate()
                ->where('uuid', $job->uuid)
                ->first();

            if (! $locked) {
                return ['response' => ['uuid' => $job->uuid, 'status' => 'not_found'], 'ack' => false];
            }
            if ($locked->isTerminal()) {
                return ['response' => ['uuid' => $locked->uuid, 'status' => $locked->status, 'already' => true], 'ack' => false];
            }
            $job = $locked;

            if (empty($records)) {
                $this->finish($job, SearchJob::STATUS_NO_RESULTS, null, 0);
                $attempt?->update([
                    'status' => 'completed',
                    'outcome' => 'no_results',
                    'usable_results_count' => 0,
                    'completed_at' => now(),
                ]);

                return [
                    'response' => ['uuid' => $job->uuid, 'status' => SearchJob::STATUS_NO_RESULTS, 'imported' => 0],
                    'ack' => true,
                ];
            }

            $imported = null;
            try {
                $imported = $this->importer->importResults($records);
            } catch (\Throwable $e) {
                // Importer failure: count it on the attempt and fail terminally
                // after a small limit, so a poison record can never replay forever.
                report($e);

                $meta = is_array($attempt?->metadata) ? $attempt->metadata : [];
                $failures = ((int) ($meta['import_failures'] ?? 0)) + 1;
                $limit = max(1, (int) config('searchjobs.import_failure_limit', 3));
                $meta['import_failures'] = $failures;

                if ($failures >= $limit) {
                    $this->finish($job, SearchJob::STATUS_FAILED, 'Import failed after ' . $failures . ' attempts');
                    $attempt?->update([
                        'status' => 'failed',
                        'outcome' => 'failed',
                        'error_message' => 'Import failed: ' . $e->getMessage(),
                        'completed_at' => now(),
                        'metadata' => $meta,
                    ]);

                    return [
                        'response' => ['uuid' => $job->uuid, 'status' => SearchJob::STATUS_FAILED, 'error' => 'import_failed'],
                        'ack' => false,
                    ];
                }

                $attempt?->update(['metadata' => $meta]);

                return [
                    'response' => ['uuid' => $job->uuid, 'status' => $job->status, 'note' => 'import_failed'],
                    'ack' => false,
                ];
            }

            if ($imported < 1) {
                $this->finish($job, SearchJob::STATUS_NO_RESULTS, 'No record was importable', 0);
                $attempt?->update([
                    'status' => 'completed',
                    'outcome' => 'no_results',
                    'usable_results_count' => 0,
                    'completed_at' => now(),
                ]);

                return [
                    'response' => ['uuid' => $job->uuid, 'status' => SearchJob::STATUS_NO_RESULTS, 'imported' => $imported],
                    'ack' => true,
                ];
            }

            $this->finish($job, SearchJob::STATUS_SUCCEEDED, null, $imported);
            $attempt?->update([
                'status' => 'completed',
                'outcome' => 'succeeded',
                'usable_results_count' => $imported,
                'completed_at' => now(),
            ]);

            return [
                'response' => ['uuid' => $job->uuid, 'status' => SearchJob::STATUS_SUCCEEDED, 'imported' => $imported],
                'ack' => true,
            ];
        });

        // 3. Ack outside the transaction (provider HTTP).
        if ($outcome['ack']) {
            $this->safeAck($ref);
        }

        return $outcome['response'];
    }

    /**
     * Terminal-fail a job under a short row lock (no provider HTTP inside).
     */
    protected function finalizeFailure(SearchJob $job, string $message, string $error): array
    {
        return DB::transaction(function () use ($job, $message, $error) {
            $locked = SearchJob::query()
                ->lockForUpdate()
                ->where('uuid', $job->uuid)
                ->first();

            if (! $locked) {
                return ['uuid' => $job->uuid, 'status' => 'not_found'];
            }
            if ($locked->isTerminal()) {
                return ['uuid' => $locked->uuid, 'status' => $locked->status, 'already' => true];
            }

            $this->finish($locked, SearchJob::STATUS_FAILED, $message);

            $locked->attempts()
                ->reorder('sequence', 'desc')
                ->first()
                ?->update([
                    'status' => 'failed',
                    'outcome' => 'failed',
                    'error_message' => $message,
                    'completed_at' => now(),
                ]);

            return ['uuid' => $locked->uuid, 'status' => SearchJob::STATUS_FAILED, 'error' => $error];
        });
    }

    protected function safeAck(string $ref): void
    {
        try {
            $this->provider->acknowledge($ref);
        } catch (\Throwable $e) {
            // ack failure is tolerated: a later reconciler retry re-imports
            // idempotently and re-acks. Log it instead of swallowing silently (M10).
            report($e);
        }
    }

    /**
     * Set terminal status + release the active fingerprint and set message.
     *
     * A terminal job is by definition no longer in progress, so progress is
     * forced to 100 here. This keeps the persisted value truthful for every
     * consumer (React progress UI, Search History, future clients) instead of
     * leaking the last mid-flight scraper value (e.g. 12/16/45) onto a job that
     * already reached succeeded/no_results/failed.
     */
    protected function finish(SearchJob $job, string $status, ?string $message = null, ?int $resultCount = null): void
    {
        $job->status = $status;
        $job->progress = 100;
        $job->active_fingerprint = null; // free the UNIQUE dedup slot
        $job->error_summary = $message;
        $job->current_message = $message;
        $job->completed_at = now();
        if ($resultCount !== null) {
            $job->result_count = $resultCount;
        }
        $job->save();
    }
}

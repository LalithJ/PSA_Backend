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
            $this->finish($job, SearchJob::STATUS_FAILED, 'No provider reference recorded');
            return ['uuid' => $searchJobUuid, 'status' => SearchJob::STATUS_FAILED, 'error' => 'no_provider_ref'];
        }

        return $this->advanceOrFinalize($job, $attempt, $ref);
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
        $attempt = $job->attempts()->first();
        return [$attempt?->provider_reference, $attempt];
    }

    /**
     * Core per-job advance: copy native progress for non-terminal states, and
     * finalize (import+ack) exactly when the provider reports native completed.
     * Shared by the reconciler tick and the lazy finalize paths.
     */
    protected function advanceOrFinalize(SearchJob $job, ?SearchProviderAttempt $attempt, string $ref): array
    {
        try {
            $status = $this->provider->status($ref);
        } catch (ProviderJobNotFoundException $e) {
            $this->finish($job, SearchJob::STATUS_FAILED, 'Provider job not found');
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
     * Overlap-safe: serialized on a per-row DB lock so that when the 3s browser
     * poll and the 1-minute reconciler tick both observe "completed" at the same
     * moment only ONE performs the import; the other re-checks inside the lock,
     * sees the job already terminal, and no-ops. The importer is additionally
     * idempotent as a backstop.
     */
    protected function consumeCompleted(SearchJob $job, ?SearchProviderAttempt $attempt, string $ref): array
    {
        return DB::transaction(function () use ($job, $attempt, $ref) {
            // Serialize concurrent finalizers on this job's row lock, then
            // re-check terminal: whoever wins the lock imports; a queued racer
            // blocked here sees it already finalized and returns without work.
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
            $job = $locked;

            try {
                $records = $this->provider->results($ref);
            } catch (ProviderJobNotFoundException $e) {
                // The provider job is definitively gone -> TERMINAL failure (mirrors the
                // status() 404 path); do NOT leave it running.
                $this->finish($job, SearchJob::STATUS_FAILED, 'Provider job not found (results)');
                return ['uuid' => $job->uuid, 'status' => SearchJob::STATUS_FAILED,
                    'error' => 'provider_job_not_found'];
            } catch (\Throwable $e) {
                // results fetch failed -> leave running (not a retry, a later tick)
                return ['uuid' => $job->uuid, 'status' => $job->status, 'note' => 'results_unavailable'];
            }

            if (empty($records)) {
                $this->finish($job, SearchJob::STATUS_NO_RESULTS);
                // no_results still consumes/releases the job; acks the download
                $attempt?->update(['outcome' => 'no_results', 'usable_results_count' => 0]);
                $this->safeAck($ref);
                return ['uuid' => $job->uuid, 'status' => SearchJob::STATUS_NO_RESULTS, 'imported' => 0];
            }

            $imported = $this->importer->importResults($records);

            if ($imported < 1) {
                $this->finish($job, SearchJob::STATUS_NO_RESULTS, 'No record was importable');
                $attempt?->update(['outcome' => 'no_results', 'usable_results_count' => 0]);
                $this->safeAck($ref);
                return ['uuid' => $job->uuid, 'status' => SearchJob::STATUS_NO_RESULTS, 'imported' => $imported];
            }

            $this->finish($job, SearchJob::STATUS_SUCCEEDED);
            $this->safeAck($ref);
            $attempt?->update(['outcome' => 'succeeded', 'usable_results_count' => $imported]);

            return ['uuid' => $job->uuid, 'status' => SearchJob::STATUS_SUCCEEDED, 'imported' => $imported];
        });
    }

    protected function safeAck(string $ref): void
    {
        try {
            $this->provider->acknowledge($ref);
        } catch (\Throwable $e) {
            // ack failure is tolerated: a later reconciler retry re-imports
            // idempotently and re-acks.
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
    protected function finish(SearchJob $job, string $status, ?string $message = null): void
    {
        $job->status = $status;
        $job->progress = 100;
        $job->active_fingerprint = null; // free the UNIQUE dedup slot
        $job->error_summary = $message;
        $job->current_message = $message;
        $job->completed_at = now();
        $job->save();
    }
}

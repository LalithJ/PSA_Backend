<?php

namespace App\Services\SearchJobs;

use App\Models\SearchJob;
use App\Models\SearchJobSubscriber;
use App\Models\SearchProviderAttempt;
use App\Models\User;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * SearchJobService: the search_job coordinator (Search-Jobs L4/L5).
 *
 * Responsibilities:
 *   - canonicalize + fingerprint the criteria (case/whitespace-insensitive),
 *   - ACTIVE-dedup: reuse an equivalent in-progress search_job by its
 *     active_fingerprint (DB UNIQUE enforces one active job per equivalent
 *     search) and SUBSCRIBE the requesting user to it (no duplicate job),
 *   - else create a new search_job + return its public uuid,
 *   - record/own the single OurScraperProvider attempt for the job.
 *
 * This mirrors PeopleController's existing dedup behaviour but on the new
 * top-level search_jobs table. Canonicalization logic is intentionally kept the
 * same as the frozen scraper dedup (normalize -> null for absent/empty).
 */
class SearchJobService
{
    protected SearchProviderContract $provider;

    public function __construct(?SearchProviderContract $provider = null)
    {
        // Default provider = the Python provider service (7a). Swappable via
        // config('searchjobs.provider_client') for rollback to OurScraperProvider.
        $this->provider = $provider ?? app(config('searchjobs.provider_client'));
    }

    /**
     * Find an ACTIVE equivalent search_job and subscribe $user to it, returning
     * its uuid; or create + start a new one. Returns ['jobUuid'=>.., 'reused'=>bool].
     */
    public function findOrCreate(User $user, array $filters): array
    {
        $name = $this->canon($filters['name'] ?? null);
        $title = $this->canon($filters['title'] ?? null);
        $company = $this->canon($filters['company'] ?? null);
        $location = $this->canon($filters['location'] ?? null);
        $params = compact('name', 'title', 'company', 'location');

        return $this->createOrReuse($user, $params);
    }

    /**
     * Create a new search_job for these params, OR reuse an EXISTING job with the
     * same criteria (ANY status - see the permanent-dedup rule below) and
     * subscribe $user to it.
     *
     * DEDUP (two layers):
     *   1. PERMANENT, ALL-STATUS (owner rule 2026-09-24): if ANY existing job has
     *      the same `fingerprint` - regardless of status (running/completed/
     *      failed/no_results/...) - reuse it. A matching query is NEVER re-run.
     *      (An in-flight job also has a matching `fingerprint`, so this single
     *      lookup subsumes the old active_fingerprint lookup.)
     *   2. IN-FLIGHT race guard: `UNIQUE(active_fingerprint)` still rejects a
     *      second concurrent INSERT; we CATCH that and reuse the winner.
     */
    protected function createOrReuse(User $user, array $params): array
    {
        // Dedup: reuse any job with the same criteria EXCEPT technical failures.
        // A failed / provider-timed-out fingerprint must allow a fresh job; a
        // succeeded or no_results job stays reusable.
        $existing = SearchJob::query()
            ->where('fingerprint', $this->fingerprint($params))
            ->whereNotIn('status', [SearchJob::STATUS_FAILED, SearchJob::STATUS_TIMED_OUT])
            ->orderByDesc('created_at')
            ->first();

        if ($existing) {
            // Only non-owners need a subscriber row; the owner already sees the
            // job through search_jobs.user_id.
            if ((int) $existing->user_id !== (int) $user->id) {
                $this->subscribe($user, $existing->uuid);
            }
            return [
                'uuid' => $existing->uuid,
                'jobUuid' => $existing->uuid,
                'reused' => true,
                'status' => $existing->status,
            ];
        }

        // Try to reserve the active fingerprint by inserting a NEW job.
        $job = new SearchJob();
        $job->uuid = (string) Str::uuid();
        $job->user_id = $user->id;
        $job->name = $params['name'];
        $job->title = $params['title'];
        $job->company = $params['company'];
        $job->location = $params['location'];
        $job->fingerprint = $this->fingerprint($params);
        $job->active_fingerprint = $job->fingerprint; // UNIQUE => atomic dedup
        $job->status = SearchJob::STATUS_RUNNING;
        $job->started_at = now();
        $job->search_params = $params;
        $job->current_provider = config('searchjobs.own_api_provider', 'own_api');

        try {
            $job->save();
        } catch (\Illuminate\Database\QueryException $e) {
            // Lost the insert race (duplicate active_fingerprint): another request
            // inserted the same active job first. Reuse the winner.
            if ($this->isUniqueViolation($e)) {
                $winner = SearchJob::query()
                    ->where('active_fingerprint', $job->active_fingerprint)
                    ->first();
                if ($winner) {
                    if ((int) $winner->user_id !== (int) $user->id) {
                        $this->subscribe($user, $winner->uuid);
                    }
                    return [
                        'uuid' => $winner->uuid,
                        'jobUuid' => $winner->uuid,
                        'reused' => true,
                        'status' => $winner->status,
                    ];
                }
            }
            throw $e; // not a dedup race - re-raise
        }

        $this->createAttempt($job);

        return ['uuid' => $job->uuid, 'jobUuid' => $job->uuid, 'reused' => false, 'status' => $job->status];
    }

    protected function subscribe(User $user, string $jobUuid): void
    {
        SearchJobSubscriber::query()->firstOrCreate([
            'search_job_uuid' => $jobUuid,
            'user_id' => $user->id,
        ]);
    }

    protected function isUniqueViolation(\Illuminate\Database\QueryException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1062;
    }

    /**
     * Record the OurScraper provider attempt and start it on the scraper API.
     */
    protected function createAttempt(SearchJob $job): void
    {
        $idem = (string) Str::uuid();
        $attempt = new SearchProviderAttempt();
        $attempt->search_job_uuid = $job->uuid;
        $attempt->provider = $job->current_provider;
        $attempt->sequence = 1;
        $attempt->status = 'running';
        $attempt->idempotency_key = $idem;
        $attempt->started_at = now();
        $attempt->save();

        $job->current_attempt_id = $attempt->id;
        $job->save();

        try {
            $resp = $this->provider->start($job->search_params ?? [], $idem);

            // P2: a start() without a providerReference is a failed start: throw
            // inside the try so H2 removes the orphan attempt/job instead of
            // poisoning the permanent dedup fingerprint with a dead job.
            if (empty($resp['providerReference'])) {
                throw new \RuntimeException('Provider did not return a providerReference.');
            }
        } catch (\Throwable $e) {
            // The job never started. Remove the row so the permanent all-status
            // fingerprint dedup cannot reuse a dead job forever (H2).
            $attempt->delete();
            $job->delete();

            throw $e;
        }

        $attempt->provider_reference = $resp['providerReference'];
        $attempt->save();
    }

    private function canon(?string $value): ?string
    {
        return $this->normalizeSearchFilter($value);
    }

    /**
     * Same canonicalizer contract as PeopleController::normalizeSearchFilter so the
     * new top-level dedup matches the frozen semantics exactly.
     */
    private function normalizeSearchFilter(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $value = preg_replace('/\s+/', ' ', trim($value));
        return $value === '' ? null : mb_strtolower($value);
    }

    /**
     * Deterministic active-dedup fingerprint over the canonical params, matching
     * the existing scraper-job dedup approach. Not reversible; a stable hash.
     */
    private function fingerprint(array $params): string
    {
        return hash('sha256', json_encode($params));
    }
}

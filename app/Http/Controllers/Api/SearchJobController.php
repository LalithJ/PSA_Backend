<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SearchJob;
use App\Models\SearchJobSubscriber;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * GET /api/search-jobs/{searchJobUuid} — the ONLY user-facing job-status contract
 * for a people-miss search (React polls this). Authorized to the owner or any
 * subscriber. Returns native status; on 'succeeded' the frontend re-runs the local
 * people search once to surface the freshly imported person(s).
 */
class SearchJobController extends Controller
{
    /**
     * GET /api/search-jobs — the user's search jobs (owns + subscribes).
     *
     * Added (2026-09-10) for the Search History page's Ongoing / Failed /
     * No-Results sections, which previously consumed the legacy scraper-jobs
     * list (now disconnected from the dedicated scraper DB). Returns compact,
     * lead-free search-job summaries for the authenticated user (like the old
     * scraper-jobs contract but over the top-level search_jobs).
     *
     * Optional ?status= group: all (default) | running | succeeded | no_results
     * | failed. Sorted newest-first by created_at.
     */
    public function index(Request $request): JsonResponse
    {
        /** @var \App\Models\User|null $user */
        $user = $request->user();
        if (! $user) {
            return response()->json(['error' => 'unauthorized'], 401);
        }

        $status = strtolower((string) $request->query('status', 'all'));
        $limit = max(1, min(200, (int) $request->query('limit', 100)));

        // Jobs I own OR jobs I subscribe to (dedup/shared search jobs).
        $subscribedUuids = SearchJobSubscriber::query()
            ->where('user_id', $user->id)
            ->pluck('search_job_uuid');

        $query = SearchJob::query()
            ->with('attempts')
            ->where(function ($q) use ($user, $subscribedUuids) {
                $q->where('user_id', $user->id);
                // Subscriber rows are keyed by uuid; include those jobs too.
                if ($subscribedUuids->isNotEmpty()) {
                    $q->orWhereIn('uuid', $subscribedUuids);
                }
            })
            ->orderByDesc('created_at');

        if ($status !== 'all') {
            $query->where('status', $status);
        }

        $jobs = $query->limit($limit)->get();

        return response()->json([
            'success' => true,
            'jobs' => $jobs->map(fn (SearchJob $j) => [
                'searchJobUuid' => $j->uuid,
                'name' => $j->name,
                'title' => $j->title,
                'company' => $j->company,
                'location' => $j->location,
                'status' => $j->status,
                'progress' => $j->progress,
                'resultCount' => $j->result_count,
                'currentMessage' => $j->current_message,
                'provider' => $j->current_provider,
                'providerReference' => $j->attempts->sortByDesc('sequence')->first()?->provider_reference,
                'createdAt' => optional($j->created_at)->toIso8601String(),
                'startedAt' => optional($j->started_at)->toIso8601String(),
                'completedAt' => optional($j->completed_at)->toIso8601String(),
            ])->values(),
        ]);
    }

    public function show(Request $request, string $searchJobUuid): JsonResponse
    {
        /** @var \App\Models\User|null $user */
        $user = $request->user();
        if (! $user) {
            return response()->json(['error' => 'unauthorized'], 401);
        }

        /** @var SearchJob|null $job */
        $job = SearchJob::query()->with(['attempts'])->where('uuid', $searchJobUuid)->first();

        if (! $job) {
            return response()->json(['error' => 'not_found'], 404);
        }

        // owner or subscriber may read; no cross-user leak
        $isOwner = (int) $job->user_id === (int) $user->id;
        $isSubscriber = SearchJobSubscriber::query()
            ->where('search_job_uuid', $job->uuid)
            ->where('user_id', $user->id)
            ->exists();

        if (! $isOwner && ! $isSubscriber) {
            return response()->json(['error' => 'forbidden'], 403);
        }

        // Lazy completion: if the scraper reports this job native "completed"
        // (or ran into a terminal failure) RIGHT NOW, promote into people + ack +
        // finalize immediately instead of waiting for the next 10s reconciler
        // tick. This collapses final-result latency (and progress freshness) to
        // the browser poll cadence (~seconds) rather than a scheduler interval.
        // Idempotent: terminal jobs short-circuit; PromotedDataImporter is safe.
        if (! $job->isTerminal()) {
            try {
                app(\App\Services\SearchJobs\SearchJobRunner::class)->finalizeIfReady($job->uuid);
                $job->refresh();
            } catch (\Throwable $e) {
                // Never let the poll 500 if the provider is briefly unreachable;
                // fall back to returning the reconciled state and let the tick
                // (and the next poll) retry.
                report($e);
            }
        }

        $latestAttempt = $job->attempts->sortByDesc('sequence')->first();

        return response()->json([
            'searchJobUuid' => $job->uuid,
            'status' => $job->status,               // pending|running|succeeded|no_results|failed|...
            'progress' => $job->progress,
            'resultCount' => $job->result_count,
            'currentMessage' => $job->current_message,
            'provider' => $job->current_provider,
            'providerReference' => $latestAttempt?->provider_reference,
            'refreshLocalSearch' => $job->status === SearchJob::STATUS_SUCCEEDED,
            'completedAt' => optional($job->completed_at)->toIso8601String(),
        ]);
    }
}

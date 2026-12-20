<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use App\Models\ScraperJob;
use App\Models\ScraperJobSubscriber;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Controller;

class ScraperJobController extends Controller
{
    /**
     * List compact scraper-job summaries for the authenticated user: the jobs
     * they OWE plus the shared jobs they have SUBSCRIBED to (cross-user dedup).
     *
     * Deliberately returns NO lead arrays — only aggregate counts computed at
     * the SQL level over the `leads` table — so the list stays light even when
     * a user has many / large jobs. Server-side pagination + filters/sorting.
     */
    public function index(Request $request)
    {
        $userId = $request->user()->id;

        $status  = strtolower((string) $request->query('status', 'all'));
        $sort    = (string) $request->query('sort', 'date');
        $perPage = max(1, min(100, (int) $request->query('per_page', 20)));

        // Scope: jobs I own OR jobs I subscribe to (dedup/shared jobs).
        $subscribedJobUuids = ScraperJobSubscriber::query()
            ->where('user_id', $userId)
            ->pluck('job_uuid');

        $query = ScraperJob::query()
            ->where(function ($q) use ($userId, $subscribedJobUuids) {
                $q->where('user_id', $userId);
                if ($subscribedJobUuids->isNotEmpty()) {
                    $q->orWhereIn('job_uuid', $subscribedJobUuids);
                }
            });

        // Status filter: explicit states, or grouped aliases active/finished.
        $activeStates   = ['pending', 'processing'];
        $finishedStates = ['completed', 'failed'];
        if (in_array($status, $activeStates, true)) {
            $query->whereIn('status', [$status]);
        } elseif (in_array($status, $finishedStates, true)) {
            $query->whereIn('status', [$status]);
        } elseif ($status === 'active') {
            $query->whereIn('status', $activeStates);
        } elseif ($status === 'finished') {
            $query->whereIn('status', $finishedStates);
        }
        // 'all' or anything unknown => no status filter.

        // Sorting (all scoped columns exist on scraper_jobs).
        switch ($sort) {
            case 'started':
                $query->orderBy('started_at', 'desc');
                break;
            case 'completed':
                $query->orderBy('completed_at', 'desc');
                break;
            default:
                $query->orderBy('created_at', 'desc');
                break;
        }

        $page  = max(1, (int) $request->query('page', 1));
        $total = $query->count();
        $jobs  = $query->offset(($page - 1) * $perPage)->limit($perPage)->get();

        // One grouped query over leads for THIS page's job uuids (avoid N+1).
        $uuids = $jobs->pluck('job_uuid');
        $countsByJob = [];
        if ($uuids->isNotEmpty()) {
            $rows = DB::table('leads')
                ->select('job_uuid', 'status', DB::raw('COUNT(*) as c'))
                ->whereIn('job_uuid', $uuids)
                ->groupBy('job_uuid', 'status')
                ->get();
            foreach ($rows as $r) {
                $countsByJob[$r->job_uuid][$r->status] = (int) $r->c;
            }
        }

        $subscribedSet = $subscribedJobUuids->flip();
        $summaries = $jobs->map(function ($job) use ($userId, $countsByJob, $subscribedSet) {
            return $this->toSummary($job, $userId, $countsByJob[$job->job_uuid] ?? [], $subscribedSet->has($job->job_uuid));
        });

        return response()->json([
            'success' => true,
            'jobs' => $summaries,
            'meta' => [
                'total' => $total,
                'per_page' => $perPage,
                'page' => $page,
                'last_page' => (int) ceil($total / max(1, $perPage)),
                'has_more' => $page * $perPage < $total,
            ],
        ]);
    }

    /**
     * Compact summary for one job. No lead arrays; only SQL-level status counts.
     */
    private function toSummary($job, int $userId, array $statusCounts, bool $isSubscribed): array
    {
        $discovered = 0;
        $promoted   = 0;
        $failed     = 0;
        $enriched   = 0;
        foreach ($statusCounts as $status => $count) {
            if ($status === 'promoted') {
                $promoted += $count;
            } elseif ($status === 'failed') {
                $failed += $count;
            } elseif ($status === 'enriched') {
                $enriched += $count;
            }
            $discovered += $count; // every lead row is a discovered candidate
        }

        return [
            'job_uuid' => $job->job_uuid,
            'name' => $job->name,
            'title' => $job->title,
            'company' => $job->company,
            'location' => $job->location,
            'search_params' => $job->search_params,
            'search_type' => $job->search_type,
            'match_type' => $job->match_type,
            'status' => $job->status,
            'progress' => $job->progress ?? 0,
            'error_message' => $job->error_message,
            'leads_discovered' => $discovered,
            'leads_promoted' => $promoted,
            'leads_failed' => $failed,
            'leads_enriched' => $enriched,
            'is_owner' => (int) $job->user_id === (int) $userId,
            'is_subscribed' => $isSubscribed,
            'created_at' => $job->created_at,
            'started_at' => $job->started_at,
            'completed_at' => $job->completed_at,
            'updated_at' => $job->updated_at,
        ];
    }

    public function show(Request $request, $scraperJob)
    {

        try {
            $job = ScraperJob::with('leads')
                ->where('job_uuid', $scraperJob)
                ->firstOrFail();

            // Ensure user owns this job OR is a subscriber. A user who was
            // hooked onto a shared (deduped) job must also be able to poll its
            // progress; only the owner or a subscriber may see it.
            if ($job->user_id !== auth()->id()) {
                $isSubscriber = \App\Models\ScraperJobSubscriber::query()
                    ->where('job_uuid', $job->job_uuid)
                    ->where('user_id', auth()->id())
                    ->exists();
                if (!$isSubscriber) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Unauthorized access to this job'
                    ], 403);
                }
            }

            return response()->json([
                'success' => true,
                'job' => [
                    'job_uuid' => $job->job_uuid,
                    'status' => $job->status,
                    'progress' => $job->progress ?? 0,
                    'error_message' => $job->error_message,
                    'search_params' => $job->search_params,
                    'search_type' => $job->search_type,
                    'match_type' => $job->match_type,
                    'leads_count' => $job->leads->count(),
                    'leads' => $job->leads, // Full lead data if needed
                    'started_at' => $job->started_at,
                    'completed_at' => $job->completed_at,
                    'created_at' => $job->created_at,
                    'updated_at' => $job->updated_at,
                ],
                'message' => 'Job status retrieved successfully'
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Job not found'
            ], 404);
        }
    }
}

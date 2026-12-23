<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExportRequest;
use App\Models\SearchHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class AnalyticsController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $userId = $request->user()->id;
        $timeRange = $request->get('range', '30d');

        // Calculate date ranges
        $days = match ($timeRange) {
            '7d' => 7,
            '90d' => 90,
            '1y' => 365,
            default => 30,
        };
        $startDate = now()->subDays($days - 1)->startOfDay();

        // Total searches
        $totalSearches = SearchHistory::where('user_id', $userId)->count();

        $searchesInRange = SearchHistory::where('user_id', $userId)
            ->where('created_at', '>=', $startDate)
            ->count(); // Within selected range

        // Total exports
        $totalExports = ExportRequest::where('user_id', $userId)->count();

        // Top searched positions — aggregated in the DB (bounded memory; M8).
        $topPositions = SearchHistory::where('user_id', $userId)
            ->where('created_at', '>=', $startDate)
            ->whereNotNull('filters')
            // MySQL: JSON_UNQUOTE(JSON_EXTRACT(...)) turns a JSON null into the
            // 4-char string 'null', so exclude both '' and 'null' in SQL BEFORE
            // grouping/limiting (filtering after LIMIT 7 let empty buckets crowd
            // out real positions and leaked the literal 'null') (N3).
            ->whereRaw("JSON_UNQUOTE(JSON_EXTRACT(filters, '$.title')) NOT IN ('', 'null')")
            ->selectRaw("JSON_UNQUOTE(JSON_EXTRACT(filters, '$.title')) as position, COUNT(*) as count")
            ->groupBy('position')
            ->orderByDesc('count')
            ->orderBy('position')
            ->limit(7)
            ->get()
            ->filter(fn ($row) => $row->position !== null && $row->position !== '')
            ->map(fn ($row) => [
                'position' => $row->position,
                'count' => (int) $row->count,
            ])
            ->values();

        // Searches by day for the selected time range
        $searchesByDay = SearchHistory::where('user_id', $userId)
            ->where('created_at', '>=', $startDate)
            ->select(
                DB::raw('DATE(created_at) as date'),
                DB::raw('COUNT(*) as count')
            )
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->map(function ($item) {
                return [
                    'date' => $item->date,
                    'count' => $item->count,
                ];
            });

        // Fill the bucket list for the selected range (7 / 30 / 90 / 365 days).
        $dateRange = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $date = now()->subDays($i)->format('Y-m-d');
            $dateRange[$date] = ['date' => $date, 'count' => 0];
        }
        foreach ($searchesByDay as $day) {
            $dateRange[$day['date']] = ['date' => $day['date'], 'count' => $day['count']];
        }

        $positionsCount = count($topPositions);
        for ($i = $positionsCount; $i < 7; $i++) {
            $topPositions->push(['position' => '', 'count' => 0]);
        }

        // Previous period for growth calculation
        $previousStartDate = $startDate->copy()->subDays($days);

        // Previous period searches
        $previousPeriodSearches = SearchHistory::where('user_id', $userId)
            ->whereBetween('created_at', [$previousStartDate, $startDate])
            ->count();

        // Growth rate calculation
        $growthRate = $previousPeriodSearches > 0
            ? (($searchesInRange - $previousPeriodSearches) / $previousPeriodSearches) * 100
            : ($searchesInRange > 0 ? 100 : 0);

        // Exports in range
        $exportsInRange = ExportRequest::where('user_id', $userId)
            ->where('created_at', '>=', $startDate)
            ->count();

        // Export rate
        $exportRate = $searchesInRange > 0
            ? ($exportsInRange / $searchesInRange) * 100
            : 0;

        $searchesByDayFormatted = array_values($dateRange);

        return response()->json([
            'totalSearches' => $totalSearches,
            'totalExports' => $totalExports,
            'searchesInRange' => $searchesInRange,
            'exportsInRange' => $exportsInRange,
            'growthRate' => round($growthRate, 1),
            'exportRate' => round($exportRate, 1),
            'topSearchedPositions' => $topPositions,
            'searchesByDay' => $searchesByDayFormatted,
        ]);
    }
}

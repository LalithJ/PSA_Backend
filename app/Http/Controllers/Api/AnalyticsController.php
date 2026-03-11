<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SearchHistory;
use App\Models\ExportRequest;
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
        $startDate = match ($timeRange) {
            '7d' => now()->subDays(7),
            '90d' => now()->subDays(90),
            '1y' => now()->subYear(),
            default => now()->subDays(30),
        };





        // Total searches
        $totalSearches = SearchHistory::where('user_id', $userId)->count();

        $searchesInRange = SearchHistory::where('user_id', $userId)
            ->where('created_at', '>=', $startDate)
            ->count(); // Within selected range

        // Searches this month
        $searchesThisMonth = SearchHistory::where('user_id', $userId)
            ->where('created_at', '>=', now()->startOfMonth())
            ->count();

        // Total exports
        $totalExports = ExportRequest::where('user_id', $userId)->count();

        // Exports this month
        $exportsThisMonth = ExportRequest::where('user_id', $userId)
            ->where('created_at', '>=', now()->startOfMonth())
            ->count();

        // Top searched companies
        $topCompanies = SearchHistory::where('user_id', $userId)
            ->whereNotNull('filters')
            ->get()
            ->filter(function ($search) {
                return isset($search->filters['company']);
            })
            ->groupBy(function ($search) {
                return $search->filters['company'];
            })
            ->map(function ($group, $company) {
                return [
                    'company' => $company,
                    'count' => $group->count()
                ];
            })
            ->sortByDesc('count')
            ->take(7)
            ->values();

        // Top searched positions
        $topPositions = SearchHistory::where('user_id', $userId)
            ->where('created_at', '>=', $startDate)
            ->whereNotNull('filters')
            ->get()
            ->filter(function ($search) {
                return isset($search->filters['position']);
            })
            ->groupBy(function ($search) {
                return $search->filters['position'];
            })
            ->map(function ($group, $position) {
                return [
                    'position' => $position,
                    'count' => $group->count()
                ];
            })
            ->sortByDesc('count')
            ->take(7)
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
                    'count' => $item->count
                ];
            });

        $dateRange = [];
        for ($i = 29; $i >= 0; $i--) {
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
        $previousStartDate = match ($timeRange) {
            '7d' => $startDate->copy()->subDays(7),
            '30d' => $startDate->copy()->subDays(30),
            '90d' => $startDate->copy()->subDays(90),
            '1y' => $startDate->copy()->subYear(),
            default => $startDate->copy()->subDays(30),
        };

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
            'searchesByDay' => $searchesByDayFormatted, // Use formatted array
        ]);
    }
}

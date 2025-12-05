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
        $startDate = match($timeRange) {
            '7d' => now()->subDays(7),
            '90d' => now()->subDays(90),
            '1y' => now()->subYear(),
            default => now()->subDays(30),
        };

        // Total searches
        $totalSearches = SearchHistory::where('user_id', $userId)->count();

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
            ->filter(function($search) {
                return isset($search->filters['company']);
            })
            ->groupBy(function($search) {
                return $search->filters['company'];
            })
            ->map(function($group, $company) {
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
            ->whereNotNull('filters')
            ->get()
            ->filter(function($search) {
                return isset($search->filters['position']);
            })
            ->groupBy(function($search) {
                return $search->filters['position'];
            })
            ->map(function($group, $position) {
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
            ->map(function($item) {
                return [
                    'date' => $item->date,
                    'count' => $item->count
                ];
            });

        return response()->json([
            'totalSearches' => $totalSearches,
            'totalExports' => $totalExports,
            'searchesThisMonth' => $searchesThisMonth,
            'exportsThisMonth' => $exportsThisMonth,
            'topSearchedCompanies' => $topCompanies,
            'topSearchedPositions' => $topPositions,
            'searchesByDay' => $searchesByDay,
        ]);
    }
}
<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SearchHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class SearchHistoryController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $filterType = $request->get('filter', 'all');
        $sortBy = $request->get('sort', 'date');
        $limit = max(1, min(200, (int) $request->get('limit', 50)));

        $query = SearchHistory::where('user_id', $request->user()->id);

        // Apply time filters
        switch ($filterType) {
            case 'today':
                $query->whereDate('created_at', today());
                break;
            case 'week':
                $query->where('created_at', '>=', now()->subWeek());
                break;
            case 'month':
                $query->where('created_at', '>=', now()->subMonth());
                break;
        }

        // Apply sorting
        switch ($sortBy) {
            case 'results':
                $query->orderBy('results_count', 'desc');
                break;
            case 'query':
                $query->orderBy('query');
                break;
            case 'date':
            default:
                $query->orderBy('created_at', 'desc');
                break;
        }

        $history = $query->limit($limit)->get()->map(function ($item) {
            return [
                'id' => $item->id,
                'query' => $item->query ?? '',
                'filters' => $item->filters ?? [],
                'resultsCount' => $item->results_count,
                'createdAt' => $item->created_at,
                'userId' => $item->user_id,
            ];
        });

        return response()->json($history->values());
    }

    public function destroy(string $id): JsonResponse
    {
        $history = SearchHistory::where('user_id', auth()->id())->find($id);

        if (!$history) {
            return response()->json(['error' => 'Search history not found'], 404);
        }

        $history->delete();

        return response()->json(['message' => 'Search history deleted successfully']);
    }

    public function bulkDestroy(Request $request): JsonResponse
    {
        $ids = $request->validate([
            'ids' => 'required|array',
            'ids.*' => 'string|uuid'
        ])['ids'];

        $deleted = SearchHistory::where('user_id', auth()->id())
            ->whereIn('id', $ids)
            ->delete();

        return response()->json([
            'message' => "{$deleted} search history items deleted successfully"
        ]);
    }
}

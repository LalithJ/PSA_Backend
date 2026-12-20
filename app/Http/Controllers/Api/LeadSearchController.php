<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use App\Models\Lead;
use App\Models\ScraperJob;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;

class LeadSearchController extends Controller
{
    public function search(Request $request)
    {
        // 1. Validate incoming React params
        $validated = $request->validate([
            'name' => 'nullable|string',
            'title' => 'nullable|string',
            'company' => 'nullable|string',
            'location' => 'nullable|string',
        ]);

        // 2. Check local "cache" (Leads table) first
        // We use a flexible query to see if we already have matching leads
        $existingLeads = Lead::query()
            ->when($validated['name'], fn($q, $name) => $q->where('source_name', 'like', "%$name%"))
            ->when($validated['title'], fn($q, $title) => $q->where('full_data->title', 'like', "%$title%"))
            ->when($validated['company'], fn($q, $co) => $q->where('full_data->organization_name', 'like', "%$co%"))
            ->limit(10)
            ->get();

        if ($existingLeads->isNotEmpty()) {
            return response()->json([
                'success' => true,
                'type' => 'local_cache',
                'results' => $existingLeads,
                'jobUuid' => null,
                'message' => 'Found in local database'
            ]);
        }

        // 3. If nothing found, create a Scraper Job
        $jobUuid = (string) Str::uuid();

        $job = ScraperJob::create([
            'user_id' => auth()->id(), // Associate with logged in user
            'job_uuid' => $jobUuid,
            'name' => $validated['name'],
            'title' => $validated['title'],
            'company' => $validated['company'],
            'location' => $validated['location'],
            'search_type' => 'people',
            'status' => 'pending',
            'search_params' => $validated, // Store the raw request as JSON
        ]);

        return response()->json([
            'success' => true,
            'type' => 'scraper_triggered',
            'results' => null,
            'jobUuid' => $jobUuid,
            'message' => 'No local results found. Background search initiated.'
        ], 202);
    }
}

<?php

namespace App\Http\Controllers\Api;

use Illuminate\Http\Request;
use App\Models\EmailScraperJob;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use App\Http\Controllers\Controller;

class EmailScraperJobController extends Controller
{
    /**
     * Display the specified email scraper job status and leads.
     */
    public function show(Request $request, $jobUuid)
    {
        try {
            $job = EmailScraperJob::with('leads')
                ->where('job_uuid', $jobUuid)
                ->firstOrFail();

            // Ensure user owns this job (basic auth check)
            if ((int) $job->user_id !== (int) auth()->id()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized access to this job'
                ], 403);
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
                    'leads_count' => $job->leads ? $job->leads->count() : 0,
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

    public function checkProgress(Request $request, $jobUuid)
{
    try {
        $job = EmailScraperJob::where('job_uuid', $jobUuid)
            ->where('user_id', auth()->id()) // Secure boundary check
            ->firstOrFail();

        // Prepare response signature
        $responsePayload = [
            'success' => true,
            'status' => $job->status,     // 'pending', 'processing', 'completed', 'failed'
            'progress' => $job->progress ?? 0,
            'error_message' => $job->error_message,
        ];



        return response()->json($responsePayload);

    } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
        return response()->json([
            'success' => false,
            'message' => 'Job context not found or unauthorized.'
        ], 404);
    }
}
}

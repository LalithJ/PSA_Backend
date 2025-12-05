<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ExportRequest;
use App\Models\SearchHistory;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;


class ExportController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $exports = ExportRequest::where('user_id', $request->user()->id)
            ->orderBy('created_at', 'desc')
            ->limit(10)
            ->get()
            ->map(function ($export) {
                return [
                    'id' => $export->id,
                    'searchId' => $export->search_id,
                    'format' => $export->format,
                    'status' => $export->status,
                    'downloadUrl' => $export->download_url,
                    'createdAt' => $export->created_at,
                    'completedAt' => $export->completed_at,
                ];
            });

        return response()->json($exports->values());
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search_id' => 'nullable|string|uuid|exists:search_history,id',
            'format' => 'required|in:csv,pdf,excel',
            'filters' => 'nullable|array',
            'data' => 'required|array' // The actual data to export
        ]);

        $export = ExportRequest::create([
            'id' => Str::uuid(),
            'user_id' => $request->user()->id,
            'search_id' => $data['search_id'] ?? null, // <-- fix here
            'format' => $data['format'],
            'status' => 'pending',
            'download_url' => null,
        ]);

        // Simulate export processing (in real app, this would be a job)
        $this->processExport($export, $data['data'], $data['format']);

        return response()->json([
            'id' => $export->id,
            'searchId' => $export->search_id,
            'format' => $export->format,
            'status' => $export->status,
            'downloadUrl' => $export->download_url,
            'createdAt' => $export->created_at,
        ], 201);
    }

    private function processExport(ExportRequest $export, array $data, string $format): void
    {
        if ($format !== 'csv') {
            // fallback: still simulate for other formats
            sleep(2);
            $filename = "people-export-{$export->id}.{$format}";
            $export->update([
                'status' => 'completed',
                'download_url' => "/storage/exports/{$filename}",
                'completed_at' => now(),
            ]);
            return;
        }

        // 1. Build CSV rows
        $rows = [];
        $header = [
            'First Name',
            'Last Name',
            'Email',
            'Phone',
            'Company',
            'Position',
            'Location',
            'Skills',
            'LinkedIn URL',
            'Bio'
        ];
        $rows[] = $header;

        foreach ($data as $item) {
            $person = $item['person'];
            $rows[] = [
                $person['firstName'] ?? '',
                $person['lastName'] ?? '',
                $person['email'] ?? '',
                $person['phone'] ?? '',
                $person['company'] ?? '',
                $person['position'] ?? '',
                $person['location'] ?? '',
                isset($person['skills']) ? implode(', ', $person['skills']) : '',
                $person['linkedinUrl'] ?? '',
                $person['bio'] ?? '',
            ];
        }

        // 2. Generate CSV string
        $handle = fopen('php://temp', 'r+');
        foreach ($rows as $row) {
            fputcsv($handle, $row);
        }
        rewind($handle);
        $csvContent = stream_get_contents($handle);
        fclose($handle);

        // 3. Save file to storage
        $filename = "people-export-{$export->id}.csv";
        Storage::disk('public')->put("exports/{$filename}", $csvContent);

        // 4. Update export record with real download URL
        $export->update([
            'status' => 'completed',
            'download_url' => "/storage/exports/{$filename}",
            'completed_at' => now(),
        ]);
    }
}

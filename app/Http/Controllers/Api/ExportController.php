<?php

namespace App\Http\Controllers\Api;

use App\Exports\GenericCollectionExport;
use App\Http\Controllers\Controller;
use App\Models\ExportRequest;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Maatwebsite\Excel\Facades\Excel;

class ExportController extends Controller
{
    /**
     * Private disk: exports contain PII and must never be publicly addressable.
     */
    private const DISK = 'local';

    private const EXPIRY_DAYS = 7;

    public function store(Request $request)
    {
        $user = $request->user();

        // 1. Capture Inputs
        $data = $request->input('data', []);
        $format = strtolower($request->input('format', 'csv'));
        $options = $request->input('options', []);

        // 2. Filter Data based on "Include in File" checkboxes
        $reportData = collect($data)->map(function ($item) use ($options) {
            // Support both nested 'person' key and flat structure
            $person = $item['person'] ?? $item;

            $row = [];

            // Always include Full Name
            $row['Full Name'] = ($person['firstName'] ?? '') . ' ' . ($person['lastName'] ?? '');

            if (!empty($options['includeContactInfo'])) {
                $row['Email'] = $person['email'] ?? 'N/A';
                $row['Phone'] = $person['phone'] ?? 'N/A';
            }

            if (!empty($options['includeExperience'])) {
                $row['Current Company'] = $person['company'] ?? 'N/A';
                $row['Job Title'] = $person['position'] ?? 'N/A';
            }

            if (!empty($options['includeEducation'])) {
                $eduData = $person['education'] ?? [];
                $row['Education'] = is_array($eduData)
                    ? collect($eduData)->map(fn($e) => ($e['degree'] ?? '') . ' at ' . ($e['institution'] ?? ''))->implode('; ')
                    : 'N/A';
            }

            if (!empty($options['includeSkills'])) {
                $skills = $person['skills'] ?? [];
                $row['Skills'] = is_array($skills) ? implode(', ', $skills) : $skills;
            }

            if (!empty($options['includeSocialProfiles'])) {
                $row['LinkedIn'] = $person['linkedinUrl'] ?? 'N/A';
            }

            if (!empty($options['includeBio'])) {
                $row['Biography'] = $person['bio'] ?? 'N/A';
            }

            return $row;
        });

        // 3. File Generation Setup — private disk, unguessable UUID filename.
        $fileName = 'export_' . Str::uuid();
        $disk = self::DISK;

        try {
            if ($format === 'pdf') {
                $filePath = "exports/{$fileName}.pdf";
                $pdf = Pdf::loadView('exports.template', ['rows' => $reportData]);
                Storage::disk($disk)->put($filePath, $pdf->output());
            } elseif ($format === 'excel') {
                $filePath = "exports/{$fileName}.xlsx";
                Excel::store(new GenericCollectionExport($reportData), $filePath, $disk, \Maatwebsite\Excel\Excel::XLSX);
            } else {
                $filePath = "exports/{$fileName}.csv";
                Excel::store(new GenericCollectionExport($reportData), $filePath, $disk, \Maatwebsite\Excel\Excel::CSV);
            }

            $export = ExportRequest::create([
                'user_id' => $user->id,
                'format' => in_array($format, ['csv', 'pdf', 'excel'], true) ? $format : 'csv',
                'status' => 'completed',
                'file_path' => $filePath,
                'completed_at' => now(),
            ]);

            $downloadUrl = route('exports.download', ['id' => $export->id]);

            $export->update(['download_url' => $downloadUrl]);

            return response()->json([
                'success' => true,
                'id' => $export->id,
                'format' => $export->format,
                'downloadUrl' => $downloadUrl,
                'count' => $reportData->count(),
            ]);
        } catch (\Exception $e) {
            Log::error('Export Error: ' . $e->getMessage());

            return response()->json([
                'success' => false,
                'message' => 'Export failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * GET /api/exports/{id}/download
     *
     * Authenticated, ownership-checked download of a generated export.
     */
    public function download(Request $request, string $id)
    {
        $export = ExportRequest::where('id', $id)
            ->where('user_id', $request->user()->id)
            ->firstOrFail();

        if ($export->status !== 'completed' || empty($export->file_path)) {
            abort(404);
        }

        if ($export->created_at && $export->created_at->lt(now()->subDays(self::EXPIRY_DAYS))) {
            abort(410, 'Export has expired.');
        }

        if (!Storage::disk(self::DISK)->exists($export->file_path)) {
            abort(404);
        }

        $extension = pathinfo($export->file_path, PATHINFO_EXTENSION);

        return Storage::disk(self::DISK)->download($export->file_path, "export.{$extension}");
    }
}

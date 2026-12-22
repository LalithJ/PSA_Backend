<?php

namespace App\Http\Controllers\Api;

use App\Exports\GenericCollectionExport;
use App\Http\Controllers\Controller;
use App\Models\ExportRequest;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\JsonResponse;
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

    /**
     * GET /api/exports
     *
     * List the authenticated user's exports (newest first).
     */
    public function index(Request $request): JsonResponse
    {
        $exports = ExportRequest::where('user_id', $request->user()->id)
            ->orderByDesc('created_at')
            ->limit(500)
            ->get()
            ->map(fn (ExportRequest $export) => [
                'id' => $export->id,
                'format' => $export->format,
                'status' => $export->status,
                'downloadUrl' => $export->download_url,
                'created_at' => $export->created_at?->toISOString(),
                'completed_at' => $export->completed_at?->toISOString(),
            ])
            ->values();

        return response()->json(['exports' => $exports]);
    }

    public function store(Request $request)
    {
        $user = $request->user();

        // Normalise format before validation (accepts CSV / csv).
        $request->merge(['format' => strtolower((string) $request->input('format', 'csv'))]);

        $validated = $request->validate([
            'data' => 'required|array|min:1|max:5000',
            'data.*' => 'array',
            'format' => 'nullable|in:csv,pdf,excel',
            'options' => 'nullable|array',
            'options.*' => 'boolean',
        ]);

        // 1. Capture Inputs
        $data = $validated['data'];
        $format = $validated['format'] ?? 'csv';
        $options = $validated['options'] ?? [];

        // 2. Filter Data based on "Include in File" checkboxes
        $reportData = collect($data)->map(function ($item) use ($options) {
            // Support both nested 'person' key and flat structure
            $person = (is_array($item) && is_array($item['person'] ?? null))
                ? $item['person']
                : (is_array($item) ? $item : []);

            $row = [];

            // Always include Full Name
            $row['Full Name'] = $this->stringify($person['firstName'] ?? '') . ' ' . $this->stringify($person['lastName'] ?? '');

            if (!empty($options['includeContactInfo'])) {
                $row['Email'] = $this->stringify($person['email'] ?? 'N/A');
                $row['Phone'] = $this->stringify($person['phone'] ?? 'N/A');
            }

            if (!empty($options['includeExperience'])) {
                $row['Current Company'] = $this->stringify($person['company'] ?? 'N/A');
                $row['Job Title'] = $this->stringify($person['position'] ?? 'N/A');
            }

            if (!empty($options['includeEducation'])) {
                $eduData = $person['education'] ?? [];
                $row['Education'] = is_array($eduData)
                    ? collect($eduData)->map(fn($e) => is_array($e)
                        ? $this->stringify($e['degree'] ?? '') . ' at ' . $this->stringify($e['institution'] ?? '')
                        : $this->stringify($e))->implode('; ')
                    : 'N/A';
            }

            if (!empty($options['includeSkills'])) {
                $skills = $person['skills'] ?? [];
                $row['Skills'] = is_array($skills)
                    ? implode(', ', array_map(fn($s) => $this->stringify($s), $skills))
                    : $this->stringify($skills);
            }

            if (!empty($options['includeSocialProfiles'])) {
                $row['LinkedIn'] = $this->stringify($person['linkedinUrl'] ?? 'N/A');
            }

            if (!empty($options['includeBio'])) {
                $row['Biography'] = $this->stringify($person['bio'] ?? 'N/A');
            }

            return $row;
        })->map(function (array $row) {
            // Neutralise spreadsheet formula injection on every exported cell.
            return array_map(fn ($value) => $this->sanitizeSpreadsheetCell($value), $row);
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

            // Never leave a half-written file behind on the private disk.
            if (isset($filePath)) {
                Storage::disk(self::DISK)->delete($filePath);
            }

            return response()->json([
                'success' => false,
                'message' => 'Export failed.',
            ], 500);
        }
    }

    /**
     * Flatten any cell value to a string so implode()/htmlspecialchars()/Excel
     * never receive an array or object (N7).
     */
    private function stringify($value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_string($value)) {
            return $value;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_scalar($value)) {
            return (string) $value;
        }

        $encoded = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        return $encoded === false ? '' : $encoded;
    }

    private function sanitizeSpreadsheetCell($value)
    {
        if (!is_string($value) || $value === '') {
            return $value;
        }

        $first = $value[0];
        $trimmed = ltrim($value, " \t");
        $firstTrimmed = $trimmed[0] ?? '';

        if (
            in_array($first, ['=', '+', '-', '@', "\t", "\r"], true)
            || in_array($firstTrimmed, ['=', '+', '-', '@'], true)
        ) {
            return "'" . $value;
        }

        return $value;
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

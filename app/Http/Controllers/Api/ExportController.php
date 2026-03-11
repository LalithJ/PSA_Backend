<?php

namespace App\Http\Controllers\Api; // <--- FIXED THIS LINE

use App\Http\Controllers\Controller; // Required to extend the base Controller
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\GenericCollectionExport;
use Illuminate\Support\Facades\Log;

class ExportController extends Controller
{
    public function store(Request $request)
    {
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

        // 3. File Generation Setup
        $fileName = 'export_' . time();
        $disk = 'public';

        try {
            if ($format === 'pdf') {
                $filePath = "exports/{$fileName}.pdf";
                $pdf = Pdf::loadView('exports.template', ['rows' => $reportData]);
                Storage::disk($disk)->put($filePath, $pdf->output());
            } 
            elseif ($format === 'excel') {
                $filePath = "exports/{$fileName}.xlsx";
                Excel::store(new GenericCollectionExport($reportData), $filePath, $disk, \Maatwebsite\Excel\Excel::XLSX);
            } 
            else {
                $filePath = "exports/{$fileName}.csv";
                Excel::store(new GenericCollectionExport($reportData), $filePath, $disk, \Maatwebsite\Excel\Excel::CSV);
            }

            return response()->json([
                'success' => true,
                'id' => uniqid(),
                'format' => $format,
                'downloadUrl' => Storage::url($filePath),
                'count' => $reportData->count()
            ]);

        } catch (\Exception $e) {
            Log::error('Export Error: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Export failed: ' . $e->getMessage()
            ], 500);
        }
    }
}
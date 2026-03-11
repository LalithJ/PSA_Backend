namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Barryvdh\DomPDF\Facade\Pdf;
use Maatwebsite\Excel\Facades\Excel;
use App\Exports\PeopleExport; // We will create this next

class ExportController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->input('data');
        $format = $request->input('format');
        $options = $request->input('options');

        // 1. Prepare data (Logic remains the same)
        $reportData = collect($data)->map(function ($item) use ($options) {
            $person = $item['person'];
            $row = ['Name' => ($person['firstName'] ?? '') . ' ' . ($person['lastName'] ?? '')];
            
            if ($options['includeContactInfo']) $row['Email'] = $person['email'] ?? 'N/A';
            if ($options['includeSkills']) $row['Skills'] = implode(', ', $person['skills'] ?? []);
            if ($options['includeExperience']) $row['Company'] = $person['company'] ?? 'N/A';
            
            return $row;
        });

        $fileName = 'export_' . time();
        
        // 2. USE THE LIBRARIES
        if ($format === 'pdf') {
            $filePath = "exports/{$fileName}.pdf";
            $pdf = Pdf::loadView('exports.template', ['rows' => $reportData]);
            Storage::disk('public')->put($filePath, $pdf->output());
        } 
        elseif ($format === 'excel') {
            $filePath = "exports/{$fileName}.xlsx";
            // The library handles the complex Excel XML structure for you
            Excel::store(new GenericCollectionExport($reportData), $filePath, 'public');
        } 
        else {
            $filePath = "exports/{$fileName}.csv";
            Excel::store(new GenericCollectionExport($reportData), $filePath, 'public', \Maatwebsite\Excel\Excel::CSV);
        }

        return response()->json([
            'downloadUrl' => Storage::url($filePath),
            'format' => $format
        ]);
    }
}
<?php

namespace App\Console\Commands;

use App\Models\ExportRequest;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Remove export files and their ownership rows once they pass the retention
 * window (default 7 days, matching ExportController::EXPIRY_DAYS).
 */
class PruneExports extends Command
{
    protected $signature = 'exports:prune {--days=7}';

    protected $description = 'Delete expired export files and their export_requests rows.';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = now()->subDays($days);
        $deleted = 0;

        ExportRequest::where('created_at', '<', $cutoff)
            ->chunkById(100, function ($exports) use (&$deleted) {
                foreach ($exports as $export) {
                    if ($export->file_path) {
                        Storage::disk('local')->delete($export->file_path);
                    }

                    $export->delete();
                    $deleted++;
                }
            });

        $this->info("Pruned {$deleted} expired export(s).");

        return self::SUCCESS;
    }
}

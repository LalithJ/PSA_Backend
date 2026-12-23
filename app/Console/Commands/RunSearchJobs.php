<?php

namespace App\Console\Commands;

use App\Models\SearchJob;
use App\Services\SearchJobs\SearchJobRunner;
use Illuminate\Console\Command;

/**
 * Run the Search-Jobs reconciler/worker over the active (in-flight) search_jobs
 * and advance each toward a native terminal state (poll provider -> import
 * promoted_data into people -> ack -> succeed/no_results/failed).
 *
 * Idempotent + bounded: skips terminal/nonexistent jobs; a single run does a few
 * rounds of provider polling (native states are long-lived), so it is safe to run
 * every minute via the scheduler or as a standalone worker tick.
 */
class RunSearchJobs extends Command
{
    protected $signature = 'search-jobs:run {--limit=50}';
    protected $description = 'Advance in-flight search_jobs to a terminal state (poll provider, import people, ack).';

    public function __construct(protected SearchJobRunner $runner)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        // P7: clamp the batch size.
        $limit = max(1, min(500, (int) $this->option('limit')));

        // Oldest updated_at first: active/stale jobs are always reached even when
        // there are more active jobs than the batch limit (latest(created_at)
        // could starve old stuck jobs forever).
        $active = SearchJob::query()
            ->whereNotIn('status', SearchJob::TERMINAL)
            ->orderBy('updated_at')
            ->orderBy('uuid')
            ->limit($limit)
            ->get();

        if ($active->isEmpty()) {
            $this->line('No in-flight search jobs.');
            return self::SUCCESS;
        }

        $counts = [];
        foreach ($active as $job) {
            // P8: one failing job must never abort the loop for the rest.
            try {
                $out = $this->runner->runJob($job->uuid);
            } catch (\Throwable $e) {
                report($e);
                $counts['error'] = ($counts['error'] ?? 0) + 1;
                $this->line(sprintf('[%s] %s -> error: %s', substr($job->uuid, 0, 8), $job->uuid, $e->getMessage()));
                continue;
            }
            $st = $out['status'] ?? 'unknown';
            $counts[$st] = ($counts[$st] ?? 0) + 1;
            $this->line(sprintf('[%s] %s → %s', substr($job->uuid, 0, 8), $job->uuid, $st));
            if (($out['imported'] ?? 0) > 0) {
                $this->line(sprintf('       imported %d record(s) into people', $out['imported']));
            }
        }

        $this->info('Done: ' . json_encode($counts));
        return self::SUCCESS;
    }
}

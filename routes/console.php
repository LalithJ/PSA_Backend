<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Search-Jobs reconciler / backstop: every minute advance any in-flight search_jobs
// toward a native terminal state (poll provider -> import promoted_data -> ack).
// NOTE: "real-time" progress is NOT driven by this tick. The user-facing poll
// (GET /api/search-jobs/{uuid}, fired every ~3s by React) calls SearchJobRunner's
// finalizeIfReady() directly, so the actively-watched job is advanced and its
// completion promoted the moment the next poll observes it — sub-second to ~3s,
// independent of this (once-per-minute) scheduler. This tick exists only to reach
// terminal for jobs NO browser is currently polling (e.g. the tab was closed).
if (file_exists(base_path('app/Models/SearchJob.php'))) {
    Schedule::command('search-jobs:run')
        ->everyMinute()
        ->withoutOverlapping(10)
    ;
}

// Exports contain PII and expire after 7 days (ExportController::EXPIRY_DAYS).
Schedule::command('exports:prune')->daily();

// Reveal credit holds (two-phase reveal): capture holds whose enrichment job
// completed, release holds for failed / timed-out / empty jobs. This is the
// server-side backstop that works with no browser open (closed tab, AI
// campaigns); the SPA finalize call remains the fast path.
Schedule::command('email-scraper:reconcile')
    ->everyMinute()
    ->withoutOverlapping(10)
;

// AI-generation credit holds: a request that dies between the provider call
// and the capture leaves a `held` ai_gen reservation behind. Refund the same
// wallet once the hold TTL has passed (never touches a hold with a message).
Schedule::command('ai-holds:release-expired')
    ->everyMinute()
    ->withoutOverlapping(10)
;


<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\PeopleController;
use App\Http\Controllers\Api\SearchHistoryController;
use App\Http\Controllers\Api\ExportController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\ContactRevealController;
use App\Http\Controllers\Api\LeadSearchController;
use App\Http\Controllers\Api\ScraperJobController;
use App\Http\Controllers\Api\SearchJobController;
use App\Http\Controllers\Api\MessageController;
use App\Http\Controllers\Api\EmailScraperJobController;
use App\Http\Controllers\Api\TopupController;
use App\Http\Controllers\Api\StripeWebhookController;
use Illuminate\Http\Request;
// Public routes (rate limited — A2)
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');

// Stripe webhook (public, no auth — signature verified inside the controller).
Route::post('/stripe/webhook', [StripeWebhookController::class, 'handle'])->middleware('throttle:120,1');

// JVZoo IPN (public; cverify is verified inside the controller). No route
// throttle: valid IPNs are unlimited, failed signatures are limited per IP.
Route::post('/jvzoo/ipn', [\App\Http\Controllers\Api\JvzooIpnController::class, 'handle']);

// Set-password link sent to new JVZoo buyers (public, token-verified).
Route::post('/set-password', [AuthController::class, 'setPassword'])->middleware('throttle:10,1');
Route::post('/set-password/resend', [AuthController::class, 'resendSetPassword'])->middleware('throttle:5,1');

// Protected routes
Route::middleware(['auth:sanctum', 'throttle:api'])->group(function () {
    // Auth
    Route::get('/user/profile', [AuthController::class, 'profile']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // People search
    Route::post('/people/search', [PeopleController::class, 'search'])->middleware('subscription.active');
    Route::get('/people/{id}', [PeopleController::class, 'show']);
    Route::get('/my-contacts', [PeopleController::class, 'myContacts']);

    // Search history
    Route::get('/search/history', [SearchHistoryController::class, 'index']);
    Route::delete('/search/history/{id}', [SearchHistoryController::class, 'destroy']);
    Route::delete('/search/history', [SearchHistoryController::class, 'bulkDestroy']);

    // Connections routes RETIRED (2026-12-21, H1): ConnectionController queries a
    // `connections` table that no migration creates, and getSuggestedConnections
    // does not exist. Re-introduce only together with a schema + UI contract.

    // Exports
    Route::get('/exports', [ExportController::class, 'index']);
    Route::post('/exports', [ExportController::class, 'store'])->middleware('subscription.active');
    Route::get('/exports/{id}/download', [ExportController::class, 'download'])->middleware('subscription.active')->name('exports.download');

    // Analytics
    Route::get('/analytics', [AnalyticsController::class, 'index']);

    // User management
    Route::put('/user/profile', [UserController::class, 'updateProfile']);
    Route::put('/user/subscription', [UserController::class, 'updateSubscription']);
    Route::get('/plans', [UserController::class, 'plans']);

    Route::get('/user/credits', function (Request $request) {
        $user = $request->user();

        return response()->json([
            'reveal_monthly_credits' => $user->reveal_monthly_credits,
            'reveal_topup_credits' => $user->reveal_topup_credits,
            'total' => $user->reveal_monthly_credits + $user->reveal_topup_credits,
            // AI-gen wallet (previously omitted — L2)
            'ai_gen_monthly_credits' => $user->ai_gen_monthly_credits,
            'ai_gen_topup_credits' => $user->ai_gen_topup_credits,
            'ai_gen_total' => $user->ai_gen_monthly_credits + $user->ai_gen_topup_credits,
        ]);
    });

    // Search jobs (top-level people-miss contract; React polls ONLY this)
    Route::get('/search-jobs', [SearchJobController::class, 'index']);
    // F4a: the poll uses the `poll` limiter (150/min per user), not the 60/min `api` bucket.
    Route::get('/search-jobs/{searchJobUuid}', [SearchJobController::class, 'show'])->middleware('throttle:poll');

    // Lead search (RETIRED at L5: dead legacy, returns leads + creates scraper_jobs
    // directly; violates "leads never user-visible". Route removed; file kept for
    // reference until L7 cleanup.)
    // Route::post('/leads/search', [LeadSearchController::class, 'search']);

    // Scraper jobs — RETIRED (2026-09-19). Legacy people-search scraper UI that read the
    // Laravel DB's `scraper_jobs`/`leads` tables DIRECTLY, bypassing the HTTP-only scraper
    // boundary and the dedicated `psa_scraper_db`. Verified no rendered UI / live caller uses
    // these (React Search History was repointed to /api/search-jobs on 2026-09-10). Removed
    // per the Search-Jobs L7 retirement.
    // Route::get('/scraper-jobs', [ScraperJobController::class, 'index']);
    // Route::get('/scraper-jobs/{scraperJob}', [ScraperJobController::class, 'show']);

    // email phone search
      Route::post('/people/{personId}/reveal', [ContactRevealController::class, 'store'])->middleware('subscription.active');
      // NOTE: this is the SEPARATE email/phone-REVEAL domain (EmailScraperJob), NOT the Search-Jobs
      // people-search scraper. Renamed from /scraper/jobs/... to /emailscraper/jobs/... (2026-09-19)
      // to stop it being confused with the Search-Jobs scrape_jobs endpoints.
      Route::get('/emailscraper/jobs/{jobUuid}/progress', [EmailScraperJobController::class, 'checkProgress'])->middleware('throttle:poll');

    // AI message composer (agent.md)
    Route::get('/generated-messages', [MessageController::class, 'index']);
    Route::get('/people/{contactId}/message-context', [MessageController::class, 'context']);
    Route::post('/people/{contactId}/generate-message', [MessageController::class, 'generate'])->middleware('subscription.active');
    Route::get('/people/{contactId}/generated-messages', [MessageController::class, 'history']);
    Route::get('/generated-messages/{generatedMessage}', [MessageController::class, 'show']);
    Route::patch('/generated-messages/{generatedMessage}', [MessageController::class, 'update']);

    // Credit top-up (reveal + AI-gen wallets) — Stripe-ready
    Route::get('/topup-packages', [TopupController::class, 'packages']);
    Route::post('/topup/purchase', [TopupController::class, 'purchase'])->middleware('subscription.active');

});

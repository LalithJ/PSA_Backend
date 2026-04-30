<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\PeopleController;
use App\Http\Controllers\Api\SearchHistoryController;
use App\Http\Controllers\Api\ConnectionController;
use App\Http\Controllers\Api\ExportController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\UserController;
use Illuminate\Support\Facades\Route;
use App\Http\Controllers\Api\ContactRevealController;
// Public routes
Route::post('/login', [AuthController::class, 'login']);
Route::post('/register', [AuthController::class, 'register']);

// Protected routes
Route::middleware('auth:sanctum')->group(function () {
    // Auth
    Route::get('/user/profile', [AuthController::class, 'profile']);
    Route::post('/logout', [AuthController::class, 'logout']);

    // People search
    Route::post('/people/search', [PeopleController::class, 'search']);
    Route::get('/people/{id}', [PeopleController::class, 'show']);

    // Change /people/reveal to /contacts/reveal
    Route::post('/people/{person}/reveal', [ContactRevealController::class, 'store']);


    Route::get('/people/suggestions/connections', [PeopleController::class, 'getSuggestedConnections']);

    // Search history
    Route::get('/search/history', [SearchHistoryController::class, 'index']);
    Route::delete('/search/history/{id}', [SearchHistoryController::class, 'destroy']);
    Route::delete('/search/history', [SearchHistoryController::class, 'bulkDestroy']);

    // Connections
    Route::get('/connections', [ConnectionController::class, 'index']);
    Route::post('/connections', [ConnectionController::class, 'store']);
    Route::put('/connections/{id}/accept', [ConnectionController::class, 'accept']);
    Route::delete('/connections/{id}', [ConnectionController::class, 'destroy']);

    // Exports
    Route::get('/exports', [ExportController::class, 'index']);
    Route::post('/exports', [ExportController::class, 'store']);

    // Analytics
    Route::get('/analytics', [AnalyticsController::class, 'index']);

    // User management
    Route::put('/user/profile', [UserController::class, 'updateProfile']);
    Route::put('/user/subscription', [UserController::class, 'updateSubscription']);

    Route::get('/user/credits', function (Request $request) {
        return response()->json([
            'monthly' => $request->user()->monthly_credits,
            'topup' => $request->user()->topup_credits,
            'total' => $request->user()->monthly_credits + $request->user()->topup_credits
        ]);
    });
});

<?php

namespace App\Providers;

use App\Contracts\AIProvider;
use App\Providers\DeepSeekProvider;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * F4a: the SPA polls these paths every ~3s (~20/min per open tab).
     */
    private const POLL_PATHS = ['api/search-jobs/*', 'api/emailscraper/jobs/*'];

    private const API_RATE_PER_MINUTE = 60;

    private const POLL_RATE_PER_MINUTE = 150;

    /**
     * Register any application services.
     */
    public function register(): void
    {
        // Bind the configured AI provider (config/services.php -> config('ai.provider')).
        // Only DeepSeek is implemented for now; add more cases as providers appear.
        $this->app->singleton(AIProvider::class, function ($app) {
            return match (config('services.ai.provider')) {
                'deepseek' => new DeepSeekProvider(),
                default => new DeepSeekProvider(),
            };
        });
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Authenticated API rate limit (M-B). RouteServiceProvider is not
        // registered in Laravel 12 (bootstrap/providers.php lists only this
        // provider), so the limiters must be defined here.
        //
        // F4a: normal calls stay at 60/min per user. The poll paths are excluded
        // from this bucket and use the `poll` bucket (150/min per user) instead,
        // so polling cannot starve profile/credits/export and does not 429 at
        // 3+ tabs. NOTE: this does NOT reduce provider load - every poll still
        // triggers one provider status() call.
        RateLimiter::for('api', function (Request $request) {
            if ($request->is(self::POLL_PATHS)) {
                return Limit::none();
            }

            return Limit::perMinute(self::API_RATE_PER_MINUTE)
                ->by($request->user()?->id ?: $request->ip());
        });

        RateLimiter::for('poll', function (Request $request) {
            return Limit::perMinute(self::POLL_RATE_PER_MINUTE)
                ->by($request->user()?->id ?: $request->ip());
        });
    }
}

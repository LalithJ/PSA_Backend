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
        // provider), so the limiter must be defined here for `throttle:api`.
        RateLimiter::for('api', function (Request $request) {
            return Limit::perMinute(60)->by($request->user()?->id ?: $request->ip());
        });
    }
}

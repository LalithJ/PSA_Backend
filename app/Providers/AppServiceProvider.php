<?php

namespace App\Providers;

use App\Contracts\AIProvider;
use App\Providers\DeepSeekProvider;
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
        //
    }
}

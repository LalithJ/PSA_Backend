<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__ . '/../routes/web.php',
        api: __DIR__ . '/../routes/api.php',
        commands: __DIR__ . '/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        // JVZoo IPN: cverify is an exact hash over the posted field values. The
        // global TrimStrings / ConvertEmptyStringsToNull middleware would mutate
        // values (e.g. a trailing space in ccustname) BEFORE verification and
        // turn a valid IPN into a 403. Exempt the IPN route from both (P1).
        \Illuminate\Foundation\Http\Middleware\TrimStrings::skipWhen(
            fn ($request) => $request->is('api/jvzoo/ipn')
        );
        \Illuminate\Foundation\Http\Middleware\ConvertEmptyStringsToNull::skipWhen(
            fn ($request) => $request->is('api/jvzoo/ipn')
        );

        $middleware->api(prepend: [
            \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
            \Illuminate\Http\Middleware\HandleCors::class,
        ]);

        // Remove this line as it's redundant and can cause issues
        // $middleware->append(\Illuminate\Http\Middleware\HandleCors::class);

        // Expiry gate (subscription_expired) applied per-route.
        $middleware->alias([
            'subscription.active' => \App\Http\Middleware\EnsureSubscriptionActive::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        //
    })
    ->create();

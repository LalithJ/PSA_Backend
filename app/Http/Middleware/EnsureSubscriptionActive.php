<?php

namespace App\Http\Middleware;

use App\Services\Subscriptions\SubscriptionGate;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Blocks paid actions when the user's subscription has expired (beyond grace).
 * Applied per-route (search, reveal, AI generation, exports, top-up purchase);
 * read-only endpoints (login/logout, credits, plans, profile, set-password,
 * reactivate screen) stay open.
 */
class EnsureSubscriptionActive
{
    public function __construct(private SubscriptionGate $gate)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user && $this->gate->isExpired($user)) {
            return response()->json([
                'message' => 'Your subscription has expired. Please renew to continue.',
                'code' => 'subscription_expired',
                'expired_at' => $user->subscription_expires_at?->toIso8601String(),
            ], 403);
        }

        return $next($request);
    }
}

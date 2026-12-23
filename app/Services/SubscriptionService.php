<?php

namespace App\Services;

use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use RuntimeException;

/**
 * Subscription plan assignment.
 *
 * DECISION (2026-12): main plans and subscriptions are sold ONLY through JVZoo
 * (JVZIPN). Stripe is used ONLY for top-up packages. The Stripe subscription
 * checkout (subscribe()/createPayment()) and the webhook plan fulfilment were
 * retired; the archived implementation is the git tag
 * `archive/stripe-subscriptions-2026-12` (see docs/DECISIONS.md).
 *
 * What remains here is the Stripe-free assignment helper: assign a plan and
 * reset both monthly credit wallets. JVZoo applies plans through its own IPN
 * processor; this helper is kept for admin/internal tooling.
 */
class SubscriptionService
{
    /**
     * Apply a subscription plan: assign the plan + reset the monthly
     * allowances for BOTH credit wallets (reveal + AI-gen).
     *
     * Concurrency-safe (locks the user row).
     */
    public function applySubscription(int $userId, SubscriptionPlan $plan): void
    {
        DB::transaction(function () use ($userId, $plan) {
            $user = User::where('id', $userId)->lockForUpdate()->first();

            if (!$user) {
                throw new RuntimeException('User not found.');
            }

            $user->update([
                'subscription_plan_id' => $plan->id,
                'subscription_expires_at' => now()->addMonth(),
                'reveal_monthly_credits' => $plan->reveal_monthly_credits,
                'ai_gen_monthly_credits' => $plan->ai_gen_limit,
            ]);
        });
    }
}

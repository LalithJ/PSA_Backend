<?php

namespace App\Services;

use App\Models\SubscriptionPlan;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Laravel\Cashier\Cashier;
use RuntimeException;

/**
 * Handles subscription plan assignment (Stripe-ready).
 *
 * STRIPE COMPATIBILITY:
 * The authoritative entry point is `subscribe()`. It calls `createPayment()`,
 * which TODAY applies the plan immediately (a direct-add fallback so the plans
 * page is usable without a payment gateway). Its return shape includes
 * `stripe_checkout_url` (null for now) so that swapping in real Stripe means
 * implementing Stripe Checkout inside `createPayment()` and returning the
 * hosted checkout URL — no caller changes required.
 *
 * The `payment_gateway_required` flag on the plan controls the routing:
 *   - false (default) -> subscribe() applies the plan immediately (direct-add).
 *   - true            -> subscribe() returns a "payment required" response and
 *                        does NOT assign the plan until a real gateway/webhook
 *                        confirms payment (Stripe-ready). Prevents accidental
 *                        free plan upgrades on launch for paid plans.
 *
 * This mirrors the existing payment_gateway_required pattern on topup_packages.
 *
 * Concurrency: plan assignment uses DB::transaction + lockForUpdate on the
 * user row, matching TopUpService / CreditService / AiGenCreditService.
 */
class SubscriptionService
{
    public function __construct(private ?object $stripe = null)
    {
        // Stripe client is resolved lazily on first payment use (M4).
    }

    private function stripe(): object
    {
        return $this->stripe ??= Cashier::stripe();
    }

    /**
     * Subscribe a user to a plan (Stripe-ready entry point).
     *
     * @param  string  $billing  'monthly' or 'annual' (selects the Stripe price id).
     * @return array{ applied: bool, payment_required: bool, stripe_checkout_url: ?string, user: ?User }
     *
     * @throws RuntimeException When the plan is invalid/inactive.
     */
    public function subscribe(User $user, SubscriptionPlan $plan, string $billing = 'monthly'): array
    {
        if ($plan->payment_gateway_required) {
            $payment = $this->createPayment($user, $plan, $billing);

            return [
                'applied' => false,
                'payment_required' => true,
                'payment_configured' => !empty($payment['url']),
                'stripe_checkout_url' => $payment['url'],
                'message' => empty($payment['url'])
                    ? 'Payment is not configured for this plan.'
                    : null,
                'user' => null,
            ];
        }

        $this->applySubscription($user->id, $plan);

        return [
            'applied' => true,
            'payment_required' => false,
            'stripe_checkout_url' => null,
            'user' => $user->fresh()->load(['profile', 'plan']),
        ];
    }

    /**
     * Create a Stripe Checkout Session for a plan subscription.
     *
     * Uses the plan's monthly or annual Stripe price id. When the session is
     * completed, the Stripe webhook (`checkout.session.completed`) reads the
     * metadata and calls `applySubscription()` to assign the plan and reset
     * the user's monthly allowances for both credit wallets.
     *
     * @return array{ url: ?string, session_id: ?string }
     */
    private function createPayment(User $user, SubscriptionPlan $plan, string $billing = 'monthly'): array
    {
        $priceId = $billing === 'annual'
            ? $plan->stripe_annual_price_id
            : $plan->stripe_monthly_price_id;

        if (empty($priceId)) {
            return ['url' => null, 'session_id' => null];
        }

        $base = rtrim((string) config('stripe.base_url'), '/');
        $successPath = config('stripe.success_url_subscription', '/plans');
        $cancelPath = config('stripe.cancel_url_subscription', '/plans');
        $successUrl = config('stripe.success_url_absolute_subscription') ?: $base . '/' . ltrim($successPath, '/');
        $cancelUrl = config('stripe.cancel_url_absolute_subscription') ?: $base . '/' . ltrim($cancelPath, '/');

        $session = $this->stripe()->checkout->sessions->create([
            'mode' => 'subscription',
            'line_items' => [[
                'price' => $priceId,
                'quantity' => 1,
            ]],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'metadata' => [
                'user_id' => (string) $user->id,
                'plan_id' => (string) $plan->id,
                'billing' => $billing,
            ],
        ]);

        return ['url' => $session->url, 'session_id' => $session->id];
    }

    /**
     * Apply a confirmed subscription: assign the plan + reset the monthly
     * allowances for BOTH credit wallets (reveal + AI-gen).
     *
     * Concurrency-safe (locks the user row). Used directly by the non-payment
     * fallback and will be called from the Stripe webhook.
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

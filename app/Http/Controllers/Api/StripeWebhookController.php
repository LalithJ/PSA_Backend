<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionPlan;
use App\Models\TopupPackage;
use App\Services\SubscriptionService;
use App\Services\TopUpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;

/**
 * Stripe webhook handler.
 *
 * Listens for `checkout.session.completed` events and fulfils the order by
 * reading the session metadata we attached when creating the Checkout Session:
 *
 *   - metadata['package_id']  -> a top-up -> TopUpService::applyTopUp()
 *   - metadata['plan_id']     -> a subscription -> SubscriptionService::applySubscription()
 *
 * The signature is verified with the Stripe webhook secret before any
 * fulfilment runs, so only genuine Stripe events are processed.
 */
class StripeWebhookController extends Controller
{
    public function __construct(
        private TopUpService $topUps,
        private SubscriptionService $subscriptions,
    ) {
    }

    public function handle(Request $request): JsonResponse
    {
        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');
        $secret = config('cashier.webhook.secret');

        try {
            $event = Webhook::constructEvent(
                $payload,
                $sigHeader,
                $secret,
                (int) config('cashier.webhook.tolerance', 300),
            );
        } catch (\UnexpectedValueException | SignatureVerificationException $e) {
            return response()->json(['message' => 'Invalid payload'], 400);
        }

        if ($event->type === 'checkout.session.completed') {
            $session = $event->data->object;
            $metadata = $session->metadata ?? [];

            if (!empty($metadata['package_id'])) {
                $this->fulfilTopUp($session, $metadata);
            } elseif (!empty($metadata['plan_id'])) {
                $this->fulfilSubscription($metadata);
            }
        }

        return response()->json(['received' => true]);
    }

    /**
     * Apply a confirmed top-up to the package's wallet.
     */
    private function fulfilTopUp($session, $metadata): void
    {
        $package = TopupPackage::find((int) $metadata['package_id']);
        $userId = (int) ($metadata['user_id'] ?? $session->metadata['user_id'] ?? $session->client_reference_id);

        if (!$package || !$userId) {
            return;
        }

        $this->topUps->applyTopUp($userId, $package);
    }

    /**
     * Assign the user to the confirmed subscription plan and reset allowances.
     */
    private function fulfilSubscription($metadata): void
    {
        $plan = SubscriptionPlan::find((int) $metadata['plan_id']);
        $userId = (int) ($metadata['user_id'] ?? null);

        if (!$plan || !$userId) {
            return;
        }

        $this->subscriptions->applySubscription($userId, $plan);
    }
}

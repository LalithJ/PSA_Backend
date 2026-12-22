<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\SubscriptionPlan;
use App\Models\TopupPackage;
use App\Services\Payments\UnfulfilledPayments;
use App\Services\SubscriptionService;
use App\Services\TopUpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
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
 *
 * IDEMPOTENCY: Stripe retries deliveries on any timeout/5xx. Each event id is
 * claimed in `stripe_processed_events` (PRIMARY KEY = atomic claim) BEFORE
 * fulfilment; a duplicate delivery finds the claim and is acknowledged without
 * crediting again. If fulfilment throws, the claim is released and a 500 is
 * returned so Stripe retries.
 *
 * PAYMENT GATE: only sessions whose `payment_status` is `paid` are fulfilled.
 * Unpaid async sessions are acknowledged and fulfilled by their own
 * `checkout.session.async_payment_succeeded` event.
 */
class StripeWebhookController extends Controller
{
    private const FULFILLING_EVENTS = [
        'checkout.session.completed',
        'checkout.session.async_payment_succeeded',
    ];

    public function __construct(
        private TopUpService $topUps,
        private SubscriptionService $subscriptions,
        private UnfulfilledPayments $unfulfilled,
    ) {
    }

    public function handle(Request $request): JsonResponse
    {
        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');
        $secret = config('cashier.webhook.secret');

        // Never verify against an empty secret: stripe-php computes the HMAC
        // with an empty key, so a forged signature would match. Refuse with a
        // 5xx and alert so Stripe retries once the configuration is fixed (P8).
        if (trim((string) $secret) === '') {
            Log::error('Stripe webhook: STRIPE_WEBHOOK_SECRET is not configured; refusing to verify.');
            $this->unfulfilled->alert('stripe', 'webhook-config', 'webhook', ['reason' => 'missing_webhook_secret']);

            return response()->json(['message' => 'Webhook not configured'], 500);
        }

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

        if (!in_array($event->type, self::FULFILLING_EVENTS, true)) {
            return response()->json(['received' => true]);
        }

        $session = $event->data->object;
        $metadata = $session->metadata ?? [];

        // Only paid sessions fulfil. An unpaid async session is acknowledged
        // here and fulfilled by checkout.session.async_payment_succeeded.
        if (($session->payment_status ?? null) !== 'paid') {
            return response()->json(['received' => true, 'ignored' => 'unpaid']);
        }

        $eventId = (string) ($event->id ?? '');

        if ($eventId === '') {
            return response()->json(['message' => 'Missing event id'], 400);
        }

        if (!$this->claimEvent($eventId, (string) $event->type)) {
            // Already processed (duplicate delivery) — acknowledge, do not re-apply.
            return response()->json(['received' => true, 'duplicate' => true]);
        }

        try {
            if (!empty($metadata['package_id'])) {
                $this->fulfilTopUp($session, $metadata, $eventId, (string) $event->type);
            } elseif (!empty($metadata['plan_id'])) {
                $this->fulfilSubscription($metadata, $eventId, (string) $event->type);
            }
        } catch (\Throwable $e) {
            // Release the claim so Stripe's retry can fulfil the event. If the
            // release itself fails the claim row survives and the retry gets
            // "duplicate" — that residual case means the DB itself is failing;
            // report() is then the only signal.
            try {
                $this->releaseEvent($eventId);
            } catch (\Throwable $releaseError) {
                report($releaseError);
            }

            report($e);

            return response()->json(['message' => 'Fulfilment failed'], 500);
        }

        return response()->json(['received' => true]);
    }

    /**
     * Atomically claim an event id. Returns false when the id was already
     * claimed by an earlier delivery.
     */
    private function claimEvent(string $eventId, string $type): bool
    {
        return DB::table('stripe_processed_events')->insertOrIgnore([
            'event_id' => $eventId,
            'type' => $type,
            'processed_at' => now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]) === 1;
    }

    private function releaseEvent(string $eventId): void
    {
        DB::table('stripe_processed_events')->where('event_id', $eventId)->delete();
    }

    /**
     * Apply a confirmed top-up to the package's wallet.
     *
     * F6 (top-up only): a missing package or user id is dead-lettered BEFORE
     * returning 200. If that insert fails the exception propagates, the claim
     * is released and Stripe gets a 500 to retry — the event is never lost.
     */
    private function fulfilTopUp($session, $metadata, string $eventId = '', string $eventType = ''): void
    {
        $package = TopupPackage::find((int) $metadata['package_id']);
        $userId = (int) ($metadata['user_id'] ?? $session->metadata['user_id'] ?? $session->client_reference_id);

        if (!$package || !$userId) {
            Log::warning('Stripe webhook: top-up metadata incomplete; nothing credited.', [
                'package_id' => $metadata['package_id'] ?? null,
                'user_id' => $metadata['user_id'] ?? null,
                'session_id' => $session->id ?? null,
            ]);

            $this->unfulfilled->record('stripe', $eventId, 'topup', [
                'event_type' => $eventType,
                'reference' => (string) ($session->id ?? ''),
                'metadata' => [
                    'package_id' => $metadata['package_id'] ?? null,
                    // resolved id (may come from client_reference_id), null when 0
                    'user_id' => $userId ?: null,
                    'session_id' => $session->id ?? null,
                ],
                'reason' => !$package ? 'missing_package' : 'missing_user',
            ]);

            return;
        }

        // applyTopUp() is idempotent on a non-empty reference (the session id):
        // a second delivery for the same session (different event id) is a no-op.
        $credited = $this->topUps->applyTopUp($userId, $package, ($session->id ?? null) ?: null);

        if (! $credited) {
            Log::info('Stripe webhook: session already credited; skipping duplicate.', [
                'session_id' => $session->id ?? null,
                'event_id' => $eventId,
            ]);
        }
    }

    /**
     * Assign the user to the confirmed subscription plan and reset allowances.
     *
     * A missing plan or user id is dead-lettered (event_kind: subscription)
     * before returning 200, so a paid subscription is never lost silently.
     */
    private function fulfilSubscription($metadata, string $eventId = '', string $eventType = ''): void
    {
        $plan = SubscriptionPlan::find((int) $metadata['plan_id']);
        $userId = (int) ($metadata['user_id'] ?? null);

        if (!$plan || !$userId) {
            Log::warning('Stripe webhook: subscription metadata incomplete; no plan applied.', [
                'plan_id' => $metadata['plan_id'] ?? null,
                'user_id' => $metadata['user_id'] ?? null,
            ]);

            $this->unfulfilled->record('stripe', $eventId, 'subscription', [
                'event_type' => $eventType,
                'reference' => (string) ($metadata['plan_id'] ?? ''),
                'metadata' => [
                    'plan_id' => $metadata['plan_id'] ?? null,
                    'user_id' => $metadata['user_id'] ?? null,
                ],
                'reason' => !$plan ? 'missing_plan' : 'missing_user',
            ]);

            return;
        }

        $this->subscriptions->applySubscription($userId, $plan);
    }
}

<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\TopupPackage;
use App\Services\Payments\UnfulfilledPayments;
use App\Services\TopUpService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Laravel\Cashier\Cashier;
use Stripe\Exception\SignatureVerificationException;
use Stripe\Webhook;

/**
 * Stripe webhook handler.
 *
 * DECISION (2026-12): Stripe is used ONLY for top-up packages. Main plans and
 * subscriptions are sold ONLY through JVZoo (JVZIPN). Any Stripe subscription /
 * invoice / customer-subscription event that still arrives applies NO plan: it
 * is recorded in payment_unfulfilled_events, alerts OPS_ALERT_EMAIL (ids only)
 * and is acknowledged with 200. See docs/DECISIONS.md.
 *
 * Listens for `checkout.session.completed` events and fulfils the order by
 * reading the session metadata we attached when creating the Checkout Session:
 *
 *   - metadata['package_id']  -> a top-up -> TopUpService::applyTopUp()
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

    /** Retired Stripe subscription event families (never fulfil a plan). */
    private const RETIRED_SUBSCRIPTION_PREFIXES = [
        'customer.subscription.',
        'invoice.',
    ];

    public function __construct(
        private TopUpService $topUps,
        private UnfulfilledPayments $unfulfilled,
        private ?object $stripe = null,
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
            // Retired Stripe subscription/invoice events: never apply a plan.
            // Record + alert for manual review and acknowledge (200).
            if ($this->isRetiredSubscriptionEvent((string) $event->type)) {
                $this->recordRetiredSubscription($event, (string) ($event->id ?? ''), $event->data->object ?? null);
            }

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
            } elseif (!empty($metadata['plan_id']) || ($session->mode ?? null) === 'subscription') {
                // Stripe subscriptions are retired: no plan is applied; the event
                // is dead-lettered + alerted and acknowledged (200).
                $this->recordRetiredSubscription($event, $eventId, $session);
            } else {
                // Paid checkout.session with neither a package nor a plan:
                // incomplete metadata - dead-letter + alert (ids only).
                Log::warning('Stripe webhook: checkout session has no package_id/plan_id; nothing credited.', [
                    'event_id' => $eventId,
                    'session_id' => $session->id ?? null,
                    'user_id' => $metadata['user_id'] ?? null,
                ]);

                $this->unfulfilled->record('stripe', $eventId, 'topup', [
                    'event_type' => (string) $event->type,
                    'reference' => (string) ($session->id ?? ''),
                    'metadata' => [
                        'session_id' => $session->id ?? null,
                        'user_id' => $metadata['user_id'] ?? null,
                    ],
                    'reason' => 'missing_metadata',
                ]);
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

        // Payment verification: the session must have paid exactly this
        // package's Stripe price, its catalog subtotal (pre-discount/tax
        // `amount_subtotal`) and USD. A mismatch is never credited; it is
        // logged, alerted and dead-lettered for manual review.
        $expectedPriceId = trim((string) ($package->stripe_price_id ?? ''));
        $paidPriceId = $this->paidPriceId($session);
        $expectedCents = (int) round(((float) $package->price) * 100);
        $paidCents = isset($session->amount_subtotal) ? (int) $session->amount_subtotal : null;
        $currency = strtolower(trim((string) ($session->currency ?? '')));

        $priceMismatch = $expectedPriceId === '' || $paidPriceId === null || $paidPriceId !== $expectedPriceId;
        $amountMismatch = $paidCents === null || $paidCents !== $expectedCents;
        $currencyMismatch = $currency !== 'usd';

        if ($priceMismatch || $amountMismatch || $currencyMismatch) {
            $reason = $priceMismatch
                ? 'price_mismatch'
                : ($currencyMismatch ? 'currency_mismatch' : 'amount_mismatch');

            Log::warning('Stripe webhook: top-up payment does not match the package; nothing credited.', [
                'reason' => $reason,
                'event_id' => $eventId,
                'session_id' => $session->id ?? null,
                'package_id' => $package->id,
                'user_id' => $userId,
                'expected_price_id' => $expectedPriceId ?: null,
                'paid_price_id' => $paidPriceId,
                'expected_amount_cents' => $expectedCents,
                'paid_amount_subtotal' => $paidCents,
                'currency' => $currency ?: null,
            ]);

            $this->unfulfilled->record('stripe', $eventId, 'topup', [
                'event_type' => $eventType,
                'reference' => (string) ($session->id ?? ''),
                'metadata' => [
                    'package_id' => $package->id,
                    'user_id' => $userId,
                    'session_id' => $session->id ?? null,
                    'expected_price_id' => $expectedPriceId ?: null,
                    'paid_price_id' => $paidPriceId,
                    'expected_amount_cents' => $expectedCents,
                    'paid_amount_subtotal' => $paidCents,
                    'currency' => $currency ?: null,
                ],
                'reason' => $reason,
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
     * The Stripe price id the customer actually paid, or null when the lookup
     * succeeded but returned no price.
     *
     * The event payload does not expand `line_items`, so fall back to the
     * Stripe API (allLineItems) when the session object has none. A failed
     * lookup throws (the caller releases the claim and returns 5xx so Stripe
     * retries) - it is never treated as a price mismatch.
     */
    private function paidPriceId($session): ?string
    {
        $items = $session->line_items->data ?? null;
        if (is_array($items) && $items !== []) {
            $first = $items[0];
            $price = is_array($first) ? ($first['price'] ?? null) : ($first->price ?? null);
            $id = is_array($price) ? ($price['id'] ?? null) : ($price->id ?? null);
            if ($id) {
                return (string) $id;
            }
        }

        $sessionId = $session->id ?? null;
        if (! $sessionId) {
            return null;
        }

        // A lookup failure (network, rate limit, missing Stripe secret) is NOT
        // a price mismatch: let the exception propagate so handle() releases the
        // event claim and returns 5xx; Stripe then retries the delivery.
        $client = $this->stripe ??= Cashier::stripe();
        $list = $client->checkout->sessions->allLineItems($sessionId, ['limit' => 1]);
        $data = $list->data ?? [];
        $first = $data[0] ?? null;
        $price = is_array($first) ? ($first['price'] ?? null) : ($first->price ?? null);
        $id = is_array($price) ? ($price['id'] ?? null) : ($price->id ?? null);

        return $id ? (string) $id : null;
    }

    /**
     * True for the retired Stripe subscription event families (customer.
     * subscription.*, invoice.*). These never fulfil a plan any more.
     */
    private function isRetiredSubscriptionEvent(string $type): bool
    {
        foreach (self::RETIRED_SUBSCRIPTION_PREFIXES as $prefix) {
            if (str_starts_with($type, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A Stripe subscription/invoice/customer-subscription event still arrived.
     *
     * DECISION (2026-12): plans are sold only through JVZoo. Apply NOTHING,
     * log a warning, record the event in payment_unfulfilled_events (which
     * alerts OPS_ALERT_EMAIL) and let the webhook return 200. Ids only - no
     * card data.
     */
    private function recordRetiredSubscription($event, string $eventId, $session): void
    {
        $type = (string) ($event->type ?? '');
        $metadata = is_object($session) && isset($session->metadata) ? $session->metadata : [];

        $ids = [
            'event_type' => $type,
            'session_id' => $session->id ?? null,
            'customer_id' => $session->customer ?? null,
            'subscription_id' => $session->subscription ?? null,
            'plan_id' => $metadata['plan_id'] ?? null,
            'user_id' => $metadata['user_id'] ?? null,
        ];

        Log::warning('Stripe webhook: subscription event ignored (Stripe = top-ups only).', array_merge([
            'event_id' => $eventId,
        ], $ids));

        $this->unfulfilled->record('stripe', $eventId, 'subscription', [
            'event_type' => $type,
            'reference' => (string) ($session->id ?? ''),
            'metadata' => $ids,
            'reason' => 'stripe_subscriptions_retired',
        ]);
    }
}

<?php

namespace App\Services\Jvzoo;

use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Accounts\SetPasswordLink;
use App\Services\Payments\UnfulfilledPayments;
use App\Services\Subscriptions\SubscriptionGate;
use Illuminate\Database\QueryException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Applies a verified JVZIPN v1 notification to the local account.
 *
 * Rules (owner decisions 2026-12-21):
 *  - SALE creates or upgrades the account; expiry = now + initial_days (trial)
 *    or now + renewal_days when there is no trial; clears suspended_at.
 *  - BILL extends expiry by renewal_days and resets the monthly credits.
 *  - CANCEL-REBILL keeps access until expiry (no expiry change).
 *  - RFND / CGBK / INSF suspend immediately (suspended_at; the gate ignores
 *    grace days when it is set) — only if the product is the current one.
 *  - Entitlement never depends on ctransamount (pennies vs dollars is
 *    ambiguous); the amount is stored as received.
 */
class JvzooIpnProcessor
{
    public function __construct(
        private UnfulfilledPayments $unfulfilled,
        private SetPasswordLink $setPasswordLink,
    ) {
    }

    public function process(array $payload, string $eventKey): string
    {
        $type = strtoupper(trim((string) ($payload['ctransaction'] ?? '')));
        $productId = (string) ($payload['cproditem'] ?? '');
        $product = config('jvzoo.products.' . $productId);

        if (! is_array($product)) {
            $this->unfulfilled->record('jvzoo', $eventKey, 'jvzoo_ipn', [
                'event_type' => $type,
                'reference' => (string) ($payload['ctransreceipt'] ?? ''),
                'metadata' => ['product_id' => $productId, 'email' => $payload['ccustemail'] ?? null],
                'reason' => 'unknown_product',
            ]);

            return 'unknown_product';
        }

        $plan = SubscriptionPlan::where('slug', (string) ($product['plan'] ?? ''))->first();

        if (! $plan) {
            $this->unfulfilled->record('jvzoo', $eventKey, 'jvzoo_ipn', [
                'event_type' => $type,
                'reference' => (string) ($payload['ctransreceipt'] ?? ''),
                'metadata' => ['product_id' => $productId, 'plan' => $product['plan'] ?? null],
                'reason' => 'unknown_plan',
            ]);

            return 'unknown_plan';
        }

        $user = $this->resolveUser($payload, $eventKey);

        return match ($type) {
            'SALE' => $this->sale($payload, $product, $plan, $user, $eventKey, $type),
            'BILL' => $this->bill($payload, $product, $plan, $user, $eventKey, $type),
            'CANCEL-REBILL', 'UNCANCEL-REBILL' => 'processed',
            'RFND', 'CGBK', 'INSF' => $this->suspend($payload, $product, $plan, $user, $eventKey, $type),
            default => 'ignored',
        };
    }

    private function resolveUser(array $payload, string $eventKey): ?User
    {
        // Upsell: the parent receipt (cupsellreceipt) identifies the original
        // purchase, which is where the buyer's account lives.
        $parentReceipt = trim((string) ($payload['cupsellreceipt'] ?? ''));

        if ($parentReceipt !== '') {
            $parent = DB::table('jvzoo_ipn_events')
                ->where('receipt', $parentReceipt)
                ->where('transaction_type', 'SALE')
                ->orderBy('id')
                ->first();

            if ($parent) {
                $parentPayload = json_decode((string) $parent->payload, true) ?: [];
                $user = $this->resolveUserByVendorOrEmail($parentPayload, $eventKey);
                if ($user) {
                    return $user;
                }
            }
        }

        return $this->resolveUserByVendorOrEmail($payload, $eventKey);
    }

    private function resolveUserByVendorOrEmail(array $payload, string $eventKey = ''): ?User
    {
        $email = strtolower(trim((string) ($payload['ccustemail'] ?? '')));
        $candidate = trim((string) ($payload['cvendthru'] ?? ''));

        if ($candidate !== '' && ctype_digit($candidate)) {
            $user = User::find((int) $candidate);

            // cvendthru is a purchase-link parameter a buyer can influence, so
            // the id is only trusted when the buyer's email matches that
            // account (P7). Otherwise fall through to the email lookup.
            if ($user && $email !== '' && strtolower((string) $user->email) === $email) {
                return $user;
            }

            if ($user && $email !== '' && $eventKey !== '') {
                // A mismatch is a security signal: dead-letter + alert it with
                // identifiers only (no emails), then still apply the email lookup.
                $this->unfulfilled->record('jvzoo', $eventKey . ':cvendthru', 'jvzoo_ipn', [
                    'event_type' => $payload['ctransaction'] ?? null,
                    'reference' => (string) ($payload['ctransreceipt'] ?? ''),
                    'metadata' => [
                        'cvendthru_user_id' => $user->id,
                        'product_id' => $payload['cproditem'] ?? null,
                    ],
                    'reason' => 'cvendthru_email_mismatch',
                ]);
            }
        }

        return $email === '' ? null : User::whereRaw('LOWER(email) = ?', [$email])->first();
    }

    private function sale(array $payload, array $product, SubscriptionPlan $plan, ?User $user, string $eventKey, string $type): string
    {
        $initialDays = (int) ($product['initial_days'] ?? 0);
        $renewalDays = $product['renewal_days'] ?? null;
        $days = $initialDays > 0 ? $initialDays : (int) ($renewalDays ?? 30);
        $expiresAt = now()->addDays($days);

        $attributes = [
            'subscription_plan_id' => $plan->id,
            'reveal_monthly_credits' => $plan->reveal_monthly_credits,
            'ai_gen_monthly_credits' => $plan->ai_gen_limit,
            'subscription_expires_at' => $expiresAt,
            'subscription_source' => 'jvzoo',
            'subscription_product_id' => (string) ($payload['cproditem'] ?? ''),
            'subscription_price_paid' => $this->pricePaid($payload),
            'subscription_currency' => 'USD',
            'suspended_at' => null,
            'suspended_reason' => null,
        ];

        if ($user) {
            return $this->applySale($user, $plan, $attributes, $expiresAt);
        }

        $email = strtolower(trim((string) ($payload['ccustemail'] ?? '')));
        if ($email === '') {
            $this->unfulfilled->record('jvzoo', $eventKey, 'jvzoo_ipn', [
                'event_type' => $type,
                'reference' => (string) ($payload['ctransreceipt'] ?? ''),
                'metadata' => ['product_id' => $payload['cproditem'] ?? null],
                'reason' => 'missing_email',
            ]);

            return 'unfulfilled';
        }

        [$firstName, $lastName] = $this->splitName((string) ($payload['ccustname'] ?? ''));

        try {
            $user = DB::transaction(function () use ($email, $firstName, $lastName, $attributes) {
                $user = User::create($attributes + [
                    'first_name' => $firstName,
                    'last_name' => $lastName,
                    'email' => $email,
                    'password' => Hash::make(Str::random(40)),
                ]);

                $user->profile()->create([]);

                return $user;
            });
        } catch (QueryException $e) {
            if (! $this->isDuplicateEmail($e)) {
                throw $e;
            }

            // Concurrent account creation (or the buyer's email was registered
            // between resolveUser and create): never lose the sale — re-resolve
            // under a locking read and apply the SALE as an upgrade (P5).
            $existing = DB::transaction(function () use ($email) {
                return User::whereRaw('LOWER(email) = ?', [$email])->lockForUpdate()->first();
            });

            if (! $existing) {
                throw $e;
            }

            return $this->applySale($existing, $plan, $attributes, $expiresAt);
        }

        $this->setPasswordLink->send($user);

        return 'processed';
    }

    /**
     * Apply a SALE to an existing account: a lower-tier SALE never downgrades a
     * higher tier, and a SALE never shortens an existing (longer) expiry.
     */
    private function applySale(User $user, SubscriptionPlan $plan, array $attributes, Carbon $expiresAt): string
    {
        return DB::transaction(function () use ($user, $plan, $attributes, $expiresAt) {
            $fresh = User::whereKey($user->id)->lockForUpdate()->first();

            if (! $fresh) {
                return 'missing_user';
            }

            // A lower-tier SALE never downgrades a higher tier while that
            // higher-tier subscription is still ACTIVE (U4). An expired or
            // suspended Pro buyer returning to buy Starter must get Starter.
            $active = ! app(SubscriptionGate::class)->isExpired($fresh);

            if ($active && $this->tier($plan->slug) < $this->tier($fresh->plan?->slug)) {
                return 'ignored';
            }

            if ($fresh->subscription_expires_at && $fresh->subscription_expires_at->gt($expiresAt)) {
                $attributes['subscription_expires_at'] = $fresh->subscription_expires_at->copy();
            }

            $fresh->update($attributes);

            return 'processed';
        });
    }

    private function isDuplicateEmail(QueryException $e): bool
    {
        return (int) ($e->errorInfo[1] ?? 0) === 1062
            || str_contains($e->getMessage(), 'Duplicate entry')
            || str_contains($e->getMessage(), 'UNIQUE constraint failed');
    }

    private function bill(array $payload, array $product, SubscriptionPlan $plan, ?User $user, string $eventKey, string $type): string
    {
        if (! $user) {
            return $this->missingUser($payload, $eventKey, $type);
        }

        $renewalDays = $product['renewal_days'] ?? null;

        if ($renewalDays === null) {
            // A BILL for a product configured as non-rebilling is a config or
            // product-setup mismatch: flag it, but a PAYING customer must never
            // be locked out because of the config — renew for the default
            // period anyway (P4). A rebilling trial product must set
            // renewal_days = 30 (documented in config/jvzoo.php).
            $this->unfulfilled->record('jvzoo', $eventKey, 'jvzoo_ipn', [
                'event_type' => $type,
                'reference' => (string) ($payload['ctransreceipt'] ?? ''),
                'metadata' => ['product_id' => $payload['cproditem'] ?? null, 'reason_detail' => 'non_rebilling_product'],
                'reason' => 'non_rebilling_product',
            ]);

            $renewalDays = (int) config('jvzoo.default_renewal_days', 30);
        }

        if (! $this->isCurrentProduct($user, (string) ($payload['cproditem'] ?? ''), $plan)) {
            $this->unfulfilled->record('jvzoo', $eventKey, 'jvzoo_ipn', [
                'event_type' => $type,
                'reference' => (string) ($payload['ctransreceipt'] ?? ''),
                'metadata' => ['product_id' => $payload['cproditem'] ?? null, 'current_product_id' => $user->subscription_product_id],
                'reason' => 'bill_for_other_product',
            ]);

            return 'ignored';
        }

        return DB::transaction(function () use ($user, $payload, $plan, $renewalDays, $eventKey) {
            $fresh = User::whereKey($user->id)->lockForUpdate()->first();

            if (! $fresh) {
                return 'missing_user';
            }

            // Idempotency: a reclaimed stale event that was already applied
            // must not extend the subscription a second time (crash after the
            // user update, before the event status was saved).
            if ($fresh->jvzoo_bill_event_key !== null && $fresh->jvzoo_bill_event_key === $eventKey) {
                return 'processed';
            }

            // Extend from the expiry read UNDER the lock: two concurrent BILLs
            // must stack (each adds renewal_days to the previous result), not
            // both extend the same stale expiry.
            $base = $fresh->subscription_expires_at && $fresh->subscription_expires_at->isFuture()
                ? $fresh->subscription_expires_at
                : now();

            $fresh->update([
                'subscription_plan_id' => $plan->id,
                'reveal_monthly_credits' => $plan->reveal_monthly_credits,
                'ai_gen_monthly_credits' => $plan->ai_gen_limit,
                'subscription_expires_at' => $base->copy()->addDays((int) $renewalDays),
                'subscription_source' => 'jvzoo',
                'subscription_product_id' => (string) ($payload['cproditem'] ?? ''),
                'subscription_price_paid' => $this->pricePaid($payload),
                'jvzoo_bill_event_key' => $eventKey,
                // U3: a successful BILL lifts an INSF suspension only (the
                // recovered rebill). A refund/chargeback suspension stays
                // until a new SALE.
                'suspended_at' => $fresh->suspended_reason === 'INSF' ? null : $fresh->suspended_at,
                'suspended_reason' => $fresh->suspended_reason === 'INSF' ? null : $fresh->suspended_reason,
            ]);

            return 'processed';
        });
    }

    private function suspend(array $payload, array $product, SubscriptionPlan $plan, ?User $user, string $eventKey, string $type): string
    {
        if (! $user) {
            return $this->missingUser($payload, $eventKey, $type);
        }

        return DB::transaction(function () use ($payload, $plan, $user, $type) {
            $fresh = User::whereKey($user->id)->lockForUpdate()->first();

            if (! $fresh) {
                return 'missing_user';
            }

            // A refund of an old/other product must never suspend the current
            // plan (e.g. a Starter refund after the buyer upgraded to Pro).
            if (! $this->isCurrentProduct($fresh, (string) ($payload['cproditem'] ?? ''), $plan)) {
                return 'ignored';
            }

            $fresh->update(['suspended_at' => now(), 'suspended_reason' => $type]);

            return 'processed';
        });
    }

    private function isCurrentProduct(User $user, string $productId, SubscriptionPlan $plan): bool
    {
        if ($user->subscription_product_id !== null) {
            return $user->subscription_product_id === $productId;
        }

        return $user->plan?->slug === $plan->slug;
    }

    private function missingUser(array $payload, string $eventKey, string $type): string
    {
        $this->unfulfilled->record('jvzoo', $eventKey, 'jvzoo_ipn', [
            'event_type' => $type,
            'reference' => (string) ($payload['ctransreceipt'] ?? ''),
            'metadata' => ['email' => $payload['ccustemail'] ?? null, 'product_id' => $payload['cproditem'] ?? null],
            'reason' => 'missing_user',
        ]);

        return 'unfulfilled';
    }

    /**
     * ctransamount is stored as received — the JVZoo docs disagree on whether
     * it is pennies or dollars, and entitlement never depends on it.
     */
    private function pricePaid(array $payload): ?float
    {
        $raw = $payload['ctransamount'] ?? null;

        return is_numeric($raw) ? (float) $raw : null;
    }

    private function tier(?string $slug): int
    {
        return (int) (config('jvzoo.plan_tiers')[$slug] ?? 0);
    }

    private function splitName(string $name): array
    {
        $parts = preg_split('/\s+/', trim($name), 2, PREG_SPLIT_NO_EMPTY);

        return [$parts[0] ?? null, $parts[1] ?? null];
    }
}

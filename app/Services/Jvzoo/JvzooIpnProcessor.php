<?php

namespace App\Services\Jvzoo;

use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Services\Accounts\SetPasswordLink;
use App\Services\Payments\UnfulfilledPayments;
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

        $user = $this->resolveUser($payload);

        return match ($type) {
            'SALE' => $this->sale($payload, $product, $plan, $user, $eventKey, $type),
            'BILL' => $this->bill($payload, $product, $plan, $user, $eventKey, $type),
            'CANCEL-REBILL', 'UNCANCEL-REBILL' => 'processed',
            'RFND', 'CGBK', 'INSF' => $this->suspend($payload, $product, $plan, $user, $eventKey, $type),
            default => 'ignored',
        };
    }

    private function resolveUser(array $payload): ?User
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
                $user = $this->resolveUserByVendorOrEmail($parentPayload);
                if ($user) {
                    return $user;
                }
            }
        }

        return $this->resolveUserByVendorOrEmail($payload);
    }

    private function resolveUserByVendorOrEmail(array $payload): ?User
    {
        $candidate = trim((string) ($payload['cvendthru'] ?? ''));

        if ($candidate !== '' && ctype_digit($candidate)) {
            $user = User::find((int) $candidate);
            if ($user) {
                return $user;
            }
        }

        $email = strtolower(trim((string) ($payload['ccustemail'] ?? '')));

        return $email === '' ? null : User::whereRaw('LOWER(email) = ?', [$email])->first();
    }

    private function sale(array $payload, array $product, SubscriptionPlan $plan, ?User $user, string $eventKey, string $type): string
    {
        $initialDays = (int) ($product['initial_days'] ?? 0);
        $renewalDays = $product['renewal_days'] ?? null;
        $days = $initialDays > 0 ? $initialDays : (int) ($renewalDays ?? 30);
        $expiresAt = now()->addDays($days);

        // A lower-tier SALE never downgrades a higher-tier account.
        if ($user && $this->tier($plan->slug) < $this->tier($user->plan?->slug)) {
            return 'ignored';
        }

        // A SALE never shortens an existing (longer) expiry.
        if ($user && $user->subscription_expires_at && $user->subscription_expires_at->gt($expiresAt)) {
            $expiresAt = $user->subscription_expires_at->copy();
        }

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
        ];

        if ($user) {
            $user->update($attributes);

            return 'processed';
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

        $this->setPasswordLink->send($user);

        return 'processed';
    }

    private function bill(array $payload, array $product, SubscriptionPlan $plan, ?User $user, string $eventKey, string $type): string
    {
        if (! $user) {
            return $this->missingUser($payload, $eventKey, $type);
        }

        $renewalDays = $product['renewal_days'] ?? null;

        if ($renewalDays === null) {
            // A BILL for a product configured as non-rebilling is a config or
            // product-setup mismatch: flag it instead of silently ignoring it.
            $this->unfulfilled->record('jvzoo', $eventKey, 'jvzoo_ipn', [
                'event_type' => $type,
                'reference' => (string) ($payload['ctransreceipt'] ?? ''),
                'metadata' => ['product_id' => $payload['cproditem'] ?? null, 'reason_detail' => 'non_rebilling_product'],
                'reason' => 'non_rebilling_product',
            ]);

            return 'ignored';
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

        $base = $user->subscription_expires_at && $user->subscription_expires_at->isFuture()
            ? $user->subscription_expires_at
            : now();

        $user->update([
            'subscription_plan_id' => $plan->id,
            'reveal_monthly_credits' => $plan->reveal_monthly_credits,
            'ai_gen_monthly_credits' => $plan->ai_gen_limit,
            'subscription_expires_at' => $base->copy()->addDays((int) $renewalDays),
            'subscription_source' => 'jvzoo',
            'subscription_product_id' => (string) ($payload['cproditem'] ?? ''),
            'subscription_price_paid' => $this->pricePaid($payload),
        ]);

        return 'processed';
    }

    private function suspend(array $payload, array $product, SubscriptionPlan $plan, ?User $user, string $eventKey, string $type): string
    {
        if (! $user) {
            return $this->missingUser($payload, $eventKey, $type);
        }

        // A refund of an old/other product must never suspend the current plan
        // (e.g. a Starter refund after the buyer upgraded to Pro).
        if (! $this->isCurrentProduct($user, (string) ($payload['cproditem'] ?? ''), $plan)) {
            return 'ignored';
        }

        $user->update(['suspended_at' => now()]);

        return 'processed';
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

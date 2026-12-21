<?php

namespace App\Services\Subscriptions;

use App\Models\User;

/**
 * Expiry / entitlement check.
 *
 * Rules (owner decision 2026-12-21):
 *  - NULL subscription_expires_at means "no expiry" (legacy / not enforced).
 *  - A subscription is expired when subscription_expires_at + grace_days is in
 *    the past. Grace days come from the JVZoo product mapping for the user's
 *    current plan, falling back to config('jvzoo.default_grace_days').
 *  - CANCEL-REBILL does not touch expiry (access runs to the paid period end);
 *    RFND / CGBK / eCheck chargeback set it to now().
 */
class SubscriptionGate
{
    public function isExpired(User $user): bool
    {
        // A refund / chargeback / insufficient-funds suspension is immediate and
        // ignores expiry and grace days.
        if ($user->suspended_at !== null) {
            return true;
        }

        $expiresAt = $user->subscription_expires_at;

        if ($expiresAt === null) {
            return false;
        }

        return $expiresAt->copy()->addDays($this->graceDaysFor($user))->isPast();
    }

    public function graceDaysFor(User $user): int
    {
        $products = (array) config('jvzoo.products', []);

        // Prefer the external product id recorded on the subscription: several
        // products map to one plan (trial vs monthly) with different grace.
        $productId = $user->subscription_product_id;
        if ($productId !== null && isset($products[$productId])) {
            return (int) ($products[$productId]['grace_days'] ?? 0);
        }

        $planSlug = $user->plan?->slug;

        foreach ($products as $product) {
            if ($planSlug !== null && ($product['plan'] ?? null) === $planSlug) {
                return (int) ($product['grace_days'] ?? 0);
            }
        }

        return (int) config('jvzoo.default_grace_days', 0);
    }
}

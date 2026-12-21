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
        $expiresAt = $user->subscription_expires_at;

        if ($expiresAt === null) {
            return false;
        }

        return $expiresAt->copy()->addDays($this->graceDaysFor($user))->isPast();
    }

    public function graceDaysFor(User $user): int
    {
        $planSlug = $user->plan?->slug;

        foreach ((array) config('jvzoo.products', []) as $product) {
            if ($planSlug !== null && ($product['plan'] ?? null) === $planSlug) {
                return (int) ($product['grace_days'] ?? 0);
            }
        }

        return (int) config('jvzoo.default_grace_days', 0);
    }
}

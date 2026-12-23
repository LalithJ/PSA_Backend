# Decisions — agent007

Dated, durable product/architecture decisions. Each entry states what was decided,
why, what it changed, and how to reverse it.

---

## 2026-12-23 — Stripe = top-ups only; main plans = JVZoo only

**Decision (final):** main plans and subscriptions are sold **only** through JVZoo
(JVZIPN v1). Stripe is used **only** for one-time top-up packages. There are no
Stripe subscriptions, no plan checkout, no invoices and no customer-subscription
event handling.

**Why:**
- JVZoo is the single sales channel for Starter / Pro / Enterprise; a second
  Stripe subscription path would create a duplicate billing surface and an
  unguarded in-app plan switch.
- The Stripe subscription code was never launched; removing it keeps one source
  of truth for plan assignment (the JVZoo IPN processor).

**What was removed (live code):**
- `SubscriptionService::subscribe()` and `SubscriptionService::createPayment()`
  (Stripe Checkout `mode=subscription`, monthly/annual price ids, Cashier client).
  `SubscriptionService::applySubscription()` stays as a Stripe-free helper.
- `StripeWebhookController::fulfilSubscription()` and the `plan_id` fulfilment
  branch of `checkout.session.completed`.
- `config/stripe.php`: `success_url_subscription`, `cancel_url_subscription`,
  `success_url_absolute_subscription`, `cancel_url_absolute_subscription`.
- Tests that only covered the above (Stripe subscription checkout/webhook cases,
  PlanFeatureTest admin plan-switch cases, StripeConfigDefaultsTest subscription keys).

**Behaviour after the change:**
- `PUT /api/user/subscription` (admin or not) → **403**
  `{ "message": "Plan changes are handled through JVZoo", "code": "plan_changes_via_jvzoo" }`.
  Stripe is never called.
- Any Stripe subscription / invoice / customer-subscription event that still
  arrives (or a `checkout.session.*` with `mode=subscription` / `plan_id`) applies
  **no plan**: it is logged, recorded in `payment_unfulfilled_events`
  (`event_kind=subscription`, `reason=stripe_subscriptions_retired`), alerts
  `OPS_ALERT_EMAIL` (ids only) and the webhook returns 200.
- Top-up checkout and the top-up webhook verification are unchanged.
- JVZoo IPN code is unchanged.

**Deprecated DB columns (kept, NOT dropped):**
- `subscription_plans.stripe_monthly_price_id`, `subscription_plans.stripe_annual_price_id`,
  `subscription_plans.payment_gateway_required` (plan side) — no longer read by any
  live Stripe path. Kept for history / potential future use.
- Cashier customer columns on `users` (`stripe_id`, `pm_type`, `pm_last_four`,
  `trial_ends_at`) — unused by the top-up flow, kept.

**How to restore:** the pre-removal state is the annotated git tag
`archive/stripe-subscriptions-2026-12` (HEAD before the removal). Either
`git checkout archive/stripe-subscriptions-2026-12 -- <paths>` for individual
files, or revert the removal commit(s). The tag message lists exactly what is
archived and why.

**Do not re-add Stripe subscriptions** without a new dated decision here.

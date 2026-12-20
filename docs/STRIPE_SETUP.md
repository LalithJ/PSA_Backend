# Stripe Integration — Setup & Test Runbook

**Project:** Dissemify (Laravel backend + React SPA)
**Last verified:** 2026-08-17 — code path implemented & unit-tested; NOT live (keys placeholders).

---

## 1. Current State (what's already in place)

- **Laravel Cashier ^16.5** installed. `Cashier::stripe()` client wired in `TopUpService`/`SubscriptionService`.
- **`TopUpService::createPayment()`** — real Stripe **Checkout** one-time-payment session (mode `payment`),
  uses `topup_packages.stripe_price_id`, returns `{url, session_id}`.
- **`SubscriptionService::createPayment()`** — real Stripe **Checkout** subscription session (mode `subscription`),
  uses `subscription_plans.stripe_monthly_price_id` / `stripe_annual_price_id`, metadata `user_id` + `plan_id`.
- **`StripeWebhookController`** @ `POST /api/stripe/webhook` (public, signature-verified).
  Handles `checkout.session.completed` → calls `applyTopUp()` (top-up) / `applySubscription()` (plan), plus
  subscription lifecycle events. Cashier's default events are also wired in `config/cashier.php`.
- **`applyTopUp()`** — concurrency-safe (row lock) wallet credit + ledger row (`reveal_topup_credit`/`ai_gen_topup_credit`).
- **`applySubscription()`** — assigns plan + resets both wallets' monthly allowances.
- **`config/stripe.php`** — redirect base + success/cancel URLs (top-up + subscription).
- **Routing switch:** a package/plan routes to Stripe **only when** `payment_gateway_required = true` AND a
  `stripe_*_price_id` is set. Otherwise it takes the **direct-add fallback** (instant credit, no Stripe).

### Lever/switches overview

| Table | Column | Meaning |
|-------|--------|---------|
| `topup_packages` | `payment_gateway_required` | `1` → route top-up through Stripe Checkout |
| `topup_packages` | `stripe_price_id` | Stripe one-time price id for this package |
| `subscription_plans` | `payment_gateway_required` | `1` → route plan switch through Stripe |
| `subscription_plans` | `stripe_monthly_price_id` / `stripe_annual_price_id` | Stripe recurring price ids |

> **Tip:** Keeping most rows at `payment_gateway_required=0` = "free/direct" testing; the gateway code stays
> dormant until you flip a specific row. Flip one row at a time to verify.

---

## 2. Prerequisites

- A **Stripe account** (https://dashboard.stripe.com).
- **Test mode** enabled (toggle in dashboard top-right). Start here; never go live until the flow is verified.
- Server access (`.env`, DB, Apache) — you have root/Sudo.

---

## 3. Get Keys + Create Products/Prices (Stripe Dashboard, TEST mode)

### 3a. API keys
1. Developers → **API keys**.
2. Copy:
   - `pk_test_...` → publishable key
   - `sk_test_...` → secret key
   - (`whsec_...` comes after you create the webhook endpoint — Step 4)

### 3b. Create ONE top-up price (one-time)
1. **Products** → **+ Add product** → e.g. "Reveal Credits — 200".
2. Under **Pricing** → **One-time** → Price **$70.00** (matches the seeded packages catalog).
3. Copy the resulting `price_...` id (one-time).

### 3c. Create ONE subscription price (recurring)
1. **Products** → **+ Add product** → e.g. "Pro".
2. Under **Pricing** → **Recurring** → Monthly → **$49.00** (matches plan `price`).
3. Copy the `price_...` id (recurring monthly).
4. (Optional) Also add an annual recurring price if you plan to test annual billing.

> These are TEST prices — they appear only in test mode. Live prices must be created again under Live mode.

---

## 4. Register the Webhook Endpoint

1. Developers → **Webhooks** → **+ Add endpoint**.
2. **Endpoint URL:** `https://dissemify.com/api/stripe/webhook`
3. **Events to send:** select at minimum:
   - `checkout.session.completed`
   - `customer.subscription.created`
   - `customer.subscription.updated`
   - `customer.subscription.deleted`
4. Save → the endpoint detail page shows a **Signing secret** `whsec_...` → copy it.

---

## 5. Update Server `.env`

Edit `/var/www/html/psa_backend/.env` (or wherever the backend `.env` lives):

```
STRIPE_KEY=pk_test_***
STRIPE_SECRET=sk_test_***
STRIPE_WEBHOOK_SECRET=whsec_***

STRIPE_CURRENCY=usd
CASHIER_CURRENCY=usd

# Frontend base + redirects (already set on this server)
FRONTEND_URL=https://dissemify.com/psa_app
STRIPE_SUCCESS_URL=/credits
STRIPE_CANCEL_URL=/credits
STRIPE_SUCCESS_URL_SUBSCRIPTION=/plans
STRIPE_CANCEL_URL_SUBSCRIPTION=/plans
```

Then clear config cache and restart workers:

```bash
cd /var/www/html/psa_backend
php artisan config:clear
# if using a queue worker for webhooks/emails:
sudo systemctl restart php-worker   # or supervisorctl restart, whichever applies
```

---

## 6. Flip One Package + One Plan to Gateway Mode (SQL)

Run against the server DB (`psa_backend`). Replace the price ids with the ones you created.

```sql
-- Top-up: Reveal 200 (one-time $70) → route through Stripe
UPDATE topup_packages
SET payment_gateway_required = 1,
    stripe_price_id = 'price_REPLACE_WITH_REVEAL200'
WHERE id = 3;   -- verify id: SELECT id,wallet,credits,price FROM topup_packages;

-- Subscription: Pro (monthly $49) → route through Stripe
UPDATE subscription_plans
SET payment_gateway_required = 1,
    stripe_monthly_price_id = 'price_REPLACE_WITH_PRO_MONTHLY'
WHERE id = 2;   -- verify id: SELECT id,slug,price FROM subscription_plans;
```

**Verify you changed the right rows first:**
```sql
SELECT id, name, wallet, credits, price, payment_gateway_required, stripe_price_id FROM topup_packages;
SELECT id, slug, price, payment_gateway_required, stripe_monthly_price_id FROM subscription_plans;
```

---

## 7. Test the End-to-End Flow

### 7a. Top-up (one-time payment)
1. Browser → `https://dissemify.com/psa_app/credits`
2. Buy **"Reveal Credits — 200"**.
3. Page redirects to Stripe Checkout (test mode).
4. Pay with the **Stripe test card:** `4242 4242 4242 4242`, any future expiry, any CVC, any ZIP.
5. After payment → redirect back to `https://dissemify.com/psa_app/credits`.
6. **Confirm:** webhook fired → `applyTopUp()` credited the wallet.
   Check DB:
   ```sql
   SELECT id, user_id, type, amount, created_at
   FROM credit_transactions
   WHERE type = 'reveal_topup_credit'
   ORDER BY id DESC LIMIT 5;
   ```
   And the user's wallet balance:
   ```sql
   SELECT id, reveal_topup_credits FROM users WHERE id = <the tester user id>;
   ```
   > The wallet must credit **without** any manual DB edit — proving the webhook works.

### 7b. Subscription (recurring)
1. Browser → `https://dissemify.com/psa_app/plans`
2. Choose **Pro**.
3. Stripe Checkout → pay with test card `4242 4242 4242 4242`.
4. Redirect to `https://dissemify.com/psa_app/plans`.
5. **Confirm:** webhook → `applySubscription()` assigned Pro + reset monthly allowances.
   ```sql
   SELECT id, plan_id, reveal_monthly_credits, ai_gen_monthly_credits FROM users WHERE id = <id>;
   ```

### 7c. Negative / edge tests
- **Expired card:** `4000 0000 0000 0002` → checkout fails; wallet NOT credited.
- **Insufficient funds:** `4000 0000 0000 9995` → decline; no credit.
- **Webhook replay / bad signature:** curl the endpoint with a garbage body/signature → expect 400.
- **Cancel:** click "Cancel" in Stripe checkout → redirected to cancel URL, nothing credited.

---

## 8. Going Live (FINAL — only after test mode is fully verified)

1. Stripe dashboard → switch to **Live mode**.
2. **Re-create products/prices** in Live mode (live prices are separate from test prices).
3. Get **live** `pk_live_...`, `sk_live_...`.
4. **Register the webhook endpoint in Live mode** with the same events → copy the live `whsec_...`.
5. Update `.env` with live keys (test → live).
6. Re-flip the SQL rows to the **live** price ids (or use the seeder for a clean catalog).
7. **Before real users:** set `APP_DEBUG=false` in the server `.env`.
8. Run a live test purchase from your own account with a real card.

---

## 9. Known Notes / Gotchas

- **`config/stripe.php`** previously only defined `success_url`/`cancel_url`. The subscription keys
  (`success_url_subscription`/`cancel_url_subscription`) were **added 2026-08-17** so the
  `STRIPE_*_SUBSCRIPTION` env vars actually take effect. Before that, subscription redirects fell back to `/plans`.
- **Redirect base** is `FRONTEND_URL` (already `https://dissemify.com/psa_app`), so success/cancel land on the
  `/psa_app` SPA routes (e.g. `/psa_app/credits`, `/psa_app/plans`) — do NOT prepend `/psa_app` inside
  the `STRIPE_*_URL` env values themselves.
- **Placeholders in `.env`** (`***`) are NOT valid keys — Stripe calls fail with auth errors until real keys are set.
- A package/plan with `payment_gateway_required=0` is **instantly applied** with no payment — keep that for
  the non-paying default (registration Starter plan) and internal testing.
- **Strict redirection** only routes through Stripe when BOTH the flag and a price id are present.

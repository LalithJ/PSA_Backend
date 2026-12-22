# JVZoo onboarding + F6 scope (design only) — agent007, 2026-12-21

Status: **design proposal, no code written**. Facts below were read from the current branch
(`audit/post-merge-polish` @ `e467054`). JVZoo-side details are NOT verified — no JVZoo
documentation is in the repo; anything about IPN fields/signature is marked **NEEDS JVZOO DOC**.
See `docs/JVZOO_IPN_FACTS.md` for the JVZoo product/funnel/IPN facts collected so far
(Auto-Cancel, one-click upsell, trials, transaction types, cancel-vs-refund rules).

## 1. Feasibility — yes

JVZoo handles the card payment and calls us; our app already has everything a paid onboarding
needs: plans with credit allowances, per-user credit columns for both wallets, an expiry
column, a ledger, and a top-up path. What is missing is the IPN endpoint, a product→plan
mapping, and a way for a buyer to get a password.

## 2. How users and the basic plan work today (VERIFIED)

- **Registration** — `POST /api/register` (`AuthController::register`, public, `throttle:10,1`):
  creates the user on the **starter** plan directly and assigns `reveal_monthly_credits =
  plan.reveal_monthly_credits`, `ai_gen_monthly_credits = plan.ai_gen_limit`, both top-up
  wallets `0`, creates the `user_profiles` row in the same transaction, returns a Sanctum
  token. No payment, no e-mail verification (`email_verified_at` never set), and there is
  **no password-reset / set-password route anywhere** (grep of `routes/*.php`).
- **Plans** — `subscription_plans`: `slug`, `name`, `reveal_monthly_credits`,
  `monthly_search_limit`, `daily_search_limit`, `max_results_per_query`, `ai_gen_limit`,
  `price`, `annual_price`, `stripe_*` ids, `is_active`, `payment_gateway_required`. Seeded by
  `SubscriptionPlanSeeder` (Starter 300/100/1000/200 · Pro 1000/300/10000/800 · Enterprise
  5000/1000/50000/2400). Dev DB today: **all three `payment_gateway_required = 0`, no Stripe
  price ids**.
- **Plan change** — `PUT /api/user/subscription` → `SubscriptionService::subscribe()`:
  `payment_gateway_required = 1` → creates a Stripe Checkout **subscription** session (needs
  a `stripe_monthly_price_id` / `stripe_annual_price_id`); `= 0` → `applySubscription()`
  immediately (sets plan, `subscription_expires_at = now()+1 month`, both monthly credit
  columns). **So a Stripe subscription checkout CAN be started by the code path, but is inert
  today** (no plan flagged, no price ids) — nothing in the current data starts one.
- **Two findings that matter for the campaign (pre-existing, not caused by this branch):**
  1. Because no plan is flagged `payment_gateway_required`, **any authenticated user can
     `PUT /api/user/subscription` to `pro`/`enterprise` and get it for free**.
  2. `POST /api/register` is open and grants Starter's 300 reveal + 100 AI credits for free.
  If JVZoo becomes the only purchase channel, both must be closed (or Starter turned into a
  limited trial) or paid onboarding is undermined.
- **Wallet state on `users`**: `reveal_monthly_credits`, `reveal_topup_credits`,
  `ai_gen_monthly_credits`, `ai_gen_topup_credits`, `subscription_expires_at`,
  `last_credit_reset_at`, `ai_gen_last_reset_at`, `subscription_plan_id`. `last_credit_reset_at`
  / `ai_gen_last_reset_at` are **never written**; there is **no monthly reset job** —
  `subscription_expires_at` is only written by `applySubscription()` (Stripe path). Search
  quotas are computed live from `search_history` counts (`remaining_searches`,
  `remaining_daily_searches`), so they follow the plan row automatically.
- **Top-up path (to reuse)**: `TopUpService::purchase()` / `applyTopUp()`, `TopupPackage`
  (`wallet` reveal|ai_gen, `credits`, `price`, `payment_gateway_required`, `stripe_price_id`),
  `CreditService::charge()`, `AiGenCreditService::charge()`, ledger `credit_transactions`
  (`type` enum, `reference_id` varchar(255)).
- **JVZoo**: no code, config, route or migration references it anywhere.

## 3. JVZoo IPN handler — design proposal (no code)

**Route**: `POST /api/jvzoo/ipn` — public, no Sanctum, `throttle` ~120/min, JSON or form
parsed. Respond `200` (plain body) on success/duplicate; `5xx` on any failure we want retried;
`4xx` only for payloads that can never succeed (unknown product id, malformed).

**Verification** — **NEEDS JVZOO DOC**: exact IPN field names, how the signature/secret is
computed, and whether verification is (a) a secret/hash in the payload or (b) a callback to
JVZoo's API with the transaction id. Proposal: verify by (b) server-side lookup of the
transaction id against JVZoo's API using our vendor API key, then compare product id, amount
and buyer e-mail before acting; never trust the payload alone. Reject (403) when verification
fails; log + dead-letter the raw payload (identifiers only).

**Product → plan mapping**: new table `jvzoo_products` (`product_id` unique, `plan_slug`,
`billing` monthly|annual, `credits_override` nullable, `is_active`) — or config if the list is
tiny. Needed because JVZoo product ids are opaque and one product may map to a plan + cycle.
Seed with the real product ids once known.

**Idempotency**: the same claim-first pattern as Stripe — new generic table
`payment_events` (`provider`, `event_id` = JVZoo transaction id + payment sequence for
recurring, `event_type`, `event_kind`, `reference`, `metadata` JSON, UNIQUE(provider,event_id)).
`insertOrIgnore(...) === 1` claims it; duplicate → 200 no-op. Any `Throwable` after the claim →
release the claim and return 500 so JVZoo retries.

**Account creation / upgrade** (inside one `DB::transaction` with the claim):
- look up `users.email` = buyer e-mail (normalised lowercase);
- none → create user (random password hash, plan, monthly credits from plan, `subscription_expires_at
  = now() + cycle`, profile row);
- exists → attach/upgrade the plan and reset the monthly credits + expiry (same fields
  `applySubscription()` writes);
- **how the buyer gets a password is an open decision** (see §5). Options: (1) create the
  account and e-mail a "set your password" link (needs a new reset route + working mailer);
  (2) let the buyer register normally with the purchase e-mail and have the IPN attach the
  plan to the existing account (no mailer needed, but registration must not hand out Starter
  credits for free); (3) generate and e-mail a password (weakest).
- If anything in the transaction fails → release claim, dead-letter, 500 → JVZoo retries.

**Recurring payments**: JVZoo sends an IPN per recurring billing event (`BILL`) → reset the
monthly credits and extend `subscription_expires_at` by the cycle (this doubles as the missing
monthly reset job). Requires a distinct `event_kind`/`event_type` and a product→cycle mapping.

**Cancel / refund / chargeback** (see `JVZOO_IPN_FACTS.md`):
- `CANCEL-REBILL` = access continues to the end of the paid period — only suspend/downgrade
  if the cancelled product is the plan the user currently holds (an Auto-Cancel Starter
  cancel must never suspend a Pro user).
- `RFND` / `CGBK` = suspend/downgrade immediately; record the event.
- `BILL` failure handling is set per product on JVZoo (choose "Cancel" so a cancel IPN is sent).
- Upsell IPNs carry the parent receipt number — link the upsell to the original purchase.

**Failure recording / alerting** (same pattern as F6, one shared table):
`payment_unfulfilled_events` — see §4. Row written before returning 200; if the insert itself
fails → release claim + 500; alert e-mail after commit in try/catch; `payments:unfulfilled`
list/replay command.

## 4. F6 — scoped to the top-up path only

- Dead-letter only in `fulfilTopUp()` (missing package, missing/invalid `user_id`).
  `fulfilSubscription()` is **left untouched**.
- One generic table so plans/subscriptions/JVZoo can be added later **without a migration**:

```
payment_unfulfilled_events
  id            bigint PK
  provider      varchar(32)   -- 'stripe' (later 'jvzoo')
  event_id      varchar(255)  -- Stripe evt_... / JVZoo transaction id
  event_type    varchar(64)   -- e.g. checkout.session.completed
  event_kind    varchar(32)   -- 'topup' (later 'subscription', 'jvzoo_ipn')
  reference     varchar(255)  -- Stripe session id / JVZoo order id (nullable)
  metadata      json          -- identifiers only (user_id, package_id, plan_id, ...)
  reason        varchar(64)   -- missing_package | missing_user | ...
  status        varchar(16)   -- pending | replayed | ignored   (default pending)
  replayed_at   timestamp NULL
  created_at / updated_at
  UNIQUE (provider, event_id)
```

- Ordering: dead-letter insert (unique) **before** returning 200; if that insert throws →
  `try { releaseEvent() } catch { report() }` → 500. Alert mail after commit, inside try/catch.
- `applyTopUp(int $userId, TopupPackage $package, ?string $referenceId = null)` — default
  unchanged (package id); the webhook passes the Stripe session id so replay can check
  `credit_transactions.reference_id = session_id` before crediting.
- Replay: `php artisan payments:unfulfilled` (list) + `--replay={provider}:{event_id}`
  (dry-run unless `--confirm`), `lockForUpdate()` on the dead-letter row, ledger check, logs
  each outcome.
- Alert address: `STRIPE_OPS_EMAIL` → falls back to `Log::error` (address still TBC by owner).
- Live Stripe test-mode verification: NOT DONE (no test keys yet); unit tests with signed
  fake payloads.

## 5. Open questions for the owner

1. **JVZoo IPN spec**: sample payload (all fields), verification/signature method, test-mode
   mechanism, retry policy. (Without this the handler cannot be implemented safely.)
2. **Password for buyers**: set-password link by e-mail, register-then-attach, or generated
   password? Is a real prod mailer available?
3. **Free paths**: close public `/api/register` (or make it a limited trial) and block
   `PUT /api/user/subscription` free plan changes before launch?
4. **Product → plan mapping**: JVZoo product ids, monthly/annual, currency, any trial.
5. **Refund / chargeback rule**: downgrade immediately or at period end? Claw back top-ups?
6. **Alert address** for ops e-mails (the value sent so far is still the placeholder
   `[your email]`).
7. **Campaign date**, and **IPN-first vs F6-first** — I agree with IPN first: without it the
   campaign cannot onboard anyone; F6 protects a later, lower-volume path.

## 6. Rough effort

| Part | Estimate |
| --- | --- |
| F6 (top-up only: table, webhook changes, `applyTopUp` reference, list/replay, tests, docs) | ~3–4 h |
| JVZoo IPN handler (route, verification client, product mapping, account create/upgrade, idempotency, refunds, dead-letter reuse, tests) | ~6–8 h |
| JVZoo test-mode verification (sample IPNs) | ~1–2 h (depends on JVZoo account/test mode) |

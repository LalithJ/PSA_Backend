# JVZoo launch prep — blockers, plan catalog, expiry, SPA impact — agent007, 2026-12-21

Branch `audit/post-merge-polish`. No production actions taken.

## 1. Blockers (implemented, behind flags)

| Change | Where | Flag / behaviour |
| --- | --- | --- |
| Public self-registration closed | `AuthController::register()` | `config('auth.registration_enabled')` ← `REGISTRATION_ENABLED` (default **false**). Closed → `403 {"code":"registration_closed"}`. Local `.env` has `REGISTRATION_ENABLED=true`; production leaves it unset/false. |
| Free plan changes blocked | `UserController::updateSubscription()` | Non-admins → `403 {"code":"plan_change_not_allowed"}`. Admins = e-mails in `ADMIN_EMAILS` (comma list, `User::isAdmin()`); there is no role column, so this is env-driven. |
| No free plan | — | Catalog is Starter / Pro / Enterprise only; `free` already rejected by validation. |

**Deploy note:** production must have `REGISTRATION_ENABLED=false` (or unset) and `ADMIN_EMAILS` set to
the support/admin addresses that may still switch plans. The IPN (JVZoo) becomes the only way to
create an account or change a plan.

## 2. Plan catalog (implemented: seeder + migration `2026_12_21_000004_update_plan_prices_and_ai_credits`)

| Plan | Reveal | AI gen | Search/mo | Max/query | Price | Annual |
| --- | --- | --- | --- | --- | --- | --- |
| Starter | 300 | **300** (was 100) | 1,000 | 30 | **$15** (was $19) | **0** (was $190) |
| Pro | 1,000 | **1,000** (was 300) | 10,000 | 50 | **$39** (was $49) | **0** (was $490) |
| Enterprise | 5,000 | 1,000 | 50,000 | 70 | **$79** (was $99) | **0** (was $990) |

The $3 / 7-day Starter trial is a JVZoo product setting, not a plan column. The migration is
idempotent (update by slug) and reversible (`down()` restores the old values).

**Live JVZoo products** (`config/jvzoo.php` → `products`, owner 2026-12-22):

| Product id | Plan | Billing | `initial_days` | `renewal_days` | `grace_days` | Price |
| --- | --- | --- | --- | --- | --- | --- |
| `463081` | starter | $3 trial 7 days → $15/month rebill | 7 | 30 | 3 | 15.00 |
| `470785` | pro | $39/month upsell (no trial; SALE carries the Starter receipt in `cupsellreceipt`) | 0 | 30 | 3 | 39.00 |

Manual SQL (if not using `php artisan migrate --force`):

```sql
UPDATE `subscription_plans` SET `ai_gen_limit` = 300, `price` = 15.00, `annual_price` = 0.00 WHERE `slug` = 'starter';
UPDATE `subscription_plans` SET `ai_gen_limit` = 1000, `price` = 39.00, `annual_price` = 0.00 WHERE `slug` = 'pro';
UPDATE `subscription_plans` SET `price` = 79.00, `annual_price` = 0.00 WHERE `slug` = 'enterprise';

SET @b := (SELECT IFNULL(MAX(`batch`), 0) + 1 FROM `migrations`);
INSERT INTO `migrations` (`migration`, `batch`) VALUES
  ('2026_12_21_000004_update_plan_prices_and_ai_credits', @b);
```

Note: existing users keep their stored `reveal_monthly_credits` / `ai_gen_monthly_credits`
until their next renewal (IPN `BILL` resets them).

## 3. Expiry enforcement — report (unchanged by this commit)

- `subscription_expires_at` is **written only** by `SubscriptionService::applySubscription()`
  (`now()->addMonth()`); `register()` never sets it.
- It is **read nowhere** — no middleware (there is no `app/Http/Middleware` directory), no gate
  in search / reveal / export / message-generation / credits. An expired subscription keeps
  full access today.
- Quotas are plan-derived (`remaining_searches` counts `search_history` vs the plan row); credit
  balances are stored columns — so expiry must be enforced explicitly.
- **Decision: NULL expiry = no expiry (option a)** for now. The IPN handler must always set an
  expiry (test required).
- Production count of accounts without an expiry:

```sql
SELECT COUNT(*) AS users_with_null_expiry FROM `users` WHERE `subscription_expires_at` IS NULL;

-- optional breakdown
SELECT p.`slug`, COUNT(*) AS users
  FROM `users` u JOIN `subscription_plans` p ON p.`id` = u.`subscription_plan_id`
 WHERE u.`subscription_expires_at` IS NULL
 GROUP BY p.`slug`;
```

- Enforcement shape (not implemented): middleware on the `auth:sanctum` group returning
  `403 {"code":"subscription_expired"}` when `subscription_expires_at` is past; NULL passes.
  `CANCEL-REBILL` leaves expiry alone; `RFND` / `CGBK` / eCheck chargeback set it to `now()`.

## 4. SPA changes this scope needs (`people-search-vite`, no git — back up before editing)

1. **Hide/disable registration** — the sign-up page calls `/api/register` (`apiAdapter.signUp`);
   with the flag off it will get `403 registration_closed`. Hide the entry points and show
   "accounts are created at purchase".
2. **Hide/disable plan-change UI** — the plan cards / "switch plan" action call
   `PUT /api/user/subscription` → `403 plan_change_not_allowed`. Replace with a
   "manage your plan at the store" message.
3. **Price display** — `SubscriptionPlans.tsx` renders "Annual billing available ($X/yr)" when
   `priceAnnual` > 0; zeroing `annual_price` hides it automatically, but the monthly price text
   must show the new $15 / $39 / $79 and the Starter trial ($3 for 7 days, then $15/mo).
4. **Set-password page** — new route (e.g. `/set-password?token=…`) calling a new API endpoint
   for the e-mailed link the IPN sends to new buyers.
5. **Reactivate / suspended screen** — when the backend returns `subscription_expired` (or a
   suspended state), show a renew screen instead of a generic error.
6. **JVZoo purchase buttons** — link the plan CTA to the JVZoo product URLs (config-driven, like
   the sale site's `buyUrls`).

## 4b. Route-by-route spend table (expiry gate)

Gated = `subscription.active` middleware (403 `subscription_expired` when expired or `suspended_at` set).

| Route | Spends | Status |
| --- | --- | --- |
| `POST /api/people/search` | creates/reuses a search job → provider `start()` (Python) | **gated** |
| `POST /api/people/{id}/reveal` | reveal credit; empty value → `EmailScraperJob` start (scraper) | **gated** |
| `POST /api/people/{id}/generate-message` | AI-gen credit → DeepSeek call | **gated** |
| `POST /api/exports` | server CPU / disk (PII export) | **gated** |
| `GET /api/exports/{id}/download` | PII download | **gated** |
| `POST /api/topup/purchase` | money (Stripe Checkout) | **gated** |
| `GET /api/search-jobs/{uuid}` | provider `status()` via `finalizeIfReady` | deliberately open — the job's provider work was authorised at creation; the 1/min reconciler makes the same call; blocking would strand in-flight jobs and the SPA poll loop |
| `GET /api/emailscraper/jobs/{uuid}/progress` | none (DB read of the scraper job) | deliberately open |
| `GET /api/search-jobs`, `GET /api/exports`, `GET /api/people/{id}`, `/my-contacts`, `/search/history`, `/generated-messages*`, `/message-context`, `/analytics` | none (DB reads) | deliberately open |
| `POST /api/logout`, `GET /api/user/profile`, `PUT /api/user/profile`, `GET /api/user/credits`, `GET /api/plans`, `GET /api/topup-packages` | none | deliberately open (reactivate screen) |
| `PUT /api/user/subscription` | plan change | admin-only (403 `plan_change_not_allowed` for non-admins) |
| `POST /api/login`, `/register`, `/set-password`, `/stripe/webhook`, `/jvzoo/ipn` | auth / payment callbacks | public |

## 4c. API error codes the SPA should handle

| HTTP | `code` | When |
| --- | --- | --- |
| 403 | `subscription_expired` | expiry gate (`expired_at` included) or `suspended_at` (refund/chargeback) |
| 403 | `registration_closed` | `POST /api/register` when the flag is off |
| 403 | `plan_change_not_allowed` | `PUT /api/user/subscription` for non-admins |
| 403 | `insufficient reveal credits` / `system: reveal` | reveal wallet empty |
| 403 | `insufficient AI generation credits` / `system: ai_gen` | AI wallet empty |
| 422 | `invalid_set_password_token` | `POST /api/set-password` bad/expired token |
| 422 | standard validation errors | — |
| 429 | — (`Retry-After` header) | throttled |

## 4d. JVZoo IPN handler + migrations added (2026-12-21)

- `POST /api/jvzoo/ipn` (public, throttle 120/min): `cverify` v1 verification (constant-time) → 403 on bad
  signature; raw payload persisted in `jvzoo_ipn_events` (unique `event_key` = sha256 of
  `ctransreceipt|ctransaction|ctranstime`) → 200 only after persist, 500 on persist failure; duplicate →
  200 `duplicate:true`; processing failure after persist → dead-letter + alert + 200.
- `JvzooIpnProcessor`: SALE creates/upgrades the account (trial = `initial_days`, else `renewal_days`),
  always sets an expiry, clears `suspended_at`; BILL extends expiry by `renewal_days` + resets monthly
  credits; CANCEL-REBILL/UNCANCEL-REBILL keep access; RFND/CGBK/INSF set `suspended_at` (no grace) only
  when the product is the user's current one; unknown product/plan → dead-letter + alert + 200.
  Buyer match: `cvendthru` user id first, then e-mail. `ctransamount` stored as received.
- New columns on `users`: `suspended_at`, `subscription_source`, `subscription_product_id`,
  `subscription_price_paid`, `subscription_currency` (migration `2026_12_21_000005`).
- New tables: `payment_unfulfilled_events` (`000006`), `jvzoo_ipn_events` (`000007`).
- `POST /api/set-password` (public, throttle 10/min): Laravel password-broker token (60 min) → sets the
  password; new buyers get the link by e-mail (mail failure → `Log::error`, never fails the IPN).
- `php artisan payments:unfulfilled` lists dead-letters; `--replay=jvzoo:<event_key>` is dry-run unless
  `--confirm` (row locked, pending → replayed in the same transaction). Stripe replay arrives with F6.
- The expiry gate also blocks when `suspended_at` is set, regardless of expiry or grace days; grace days
  are resolved from `subscription_product_id` (fallback: plan, then `default_grace_days`).

## 6. Production SQL for migrations 000005-000008 (manual alternative to `php artisan migrate --force`)

Take a DB backup first. All additive (new columns / new tables).

```sql
ALTER TABLE `users`
  ADD COLUMN `suspended_at` TIMESTAMP NULL AFTER `subscription_expires_at`,
  ADD COLUMN `subscription_source` VARCHAR(32) NULL AFTER `suspended_at`,
  ADD COLUMN `subscription_product_id` VARCHAR(64) NULL AFTER `subscription_source`,
  ADD COLUMN `subscription_price_paid` DECIMAL(10,2) NULL AFTER `subscription_product_id`,
  ADD COLUMN `subscription_currency` VARCHAR(3) NULL DEFAULT 'USD' AFTER `subscription_price_paid`;

CREATE TABLE IF NOT EXISTS `payment_unfulfilled_events` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `provider` VARCHAR(32) NOT NULL,
  `event_id` VARCHAR(255) NOT NULL,
  `event_type` VARCHAR(64) NULL,
  `event_kind` VARCHAR(32) NOT NULL,
  `reference` VARCHAR(255) NULL,
  `metadata` JSON NULL,
  `reason` VARCHAR(64) NOT NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'pending',
  `replayed_at` TIMESTAMP NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `payment_unfulfilled_events_provider_event_id_unique` (`provider`,`event_id`),
  KEY `payment_unfulfilled_events_status_created_at_index` (`status`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

CREATE TABLE IF NOT EXISTS `jvzoo_ipn_events` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `event_key` VARCHAR(64) NOT NULL,
  `receipt` VARCHAR(128) NULL,
  `transaction_type` VARCHAR(32) NULL,
  `product_id` VARCHAR(64) NULL,
  `status` VARCHAR(16) NOT NULL DEFAULT 'received',
  `error` TEXT NULL,
  `payload` JSON NOT NULL,
  `processed_at` TIMESTAMP NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  UNIQUE KEY `jvzoo_ipn_events_event_key_unique` (`event_key`),
  KEY `jvzoo_ipn_events_receipt_index` (`receipt`),
  KEY `jvzoo_ipn_events_status_created_at_index` (`status`,`created_at`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

SET @b := (SELECT IFNULL(MAX(`batch`), 0) + 1 FROM `migrations`);
INSERT INTO `migrations` (`migration`, `batch`) VALUES
  ('2026_12_21_000005_add_subscription_state_to_users_table', @b),
  ('2026_12_21_000006_create_payment_unfulfilled_events_table', @b),
  ('2026_12_21_000007_create_jvzoo_ipn_events_table', @b);

-- 000008: prefix index for the session-id ledger lookup (191 × 4 = 764 bytes, safe on 5.6+)
ALTER TABLE `credit_transactions`
  ADD INDEX `credit_transactions_reference_id_index` (`reference_id`(191));

SET @b := (SELECT IFNULL(MAX(`batch`), 0) + 1 FROM `migrations`);
INSERT INTO `migrations` (`migration`, `batch`) VALUES
  ('2026_12_21_000008_add_reference_id_index_to_credit_transactions', @b);
```

Rollback:

```sql
DROP TABLE IF EXISTS `jvzoo_ipn_events`;
DROP TABLE IF EXISTS `payment_unfulfilled_events`;
ALTER TABLE `users`
  DROP COLUMN `subscription_currency`, DROP COLUMN `subscription_price_paid`,
  DROP COLUMN `subscription_product_id`, DROP COLUMN `subscription_source`, DROP COLUMN `suspended_at`;
ALTER TABLE `credit_transactions` DROP INDEX `credit_transactions_reference_id_index`;
DELETE FROM `migrations` WHERE `migration` IN (
  '2026_12_21_000005_add_subscription_state_to_users_table',
  '2026_12_21_000006_create_payment_unfulfilled_events_table',
  '2026_12_21_000007_create_jvzoo_ipn_events_table',
  '2026_12_21_000008_add_reference_id_index_to_credit_transactions');
```

## 7. F6 — Stripe top-up wiring (done)

`StripeWebhookController::fulfilTopUp()` now dead-letters a missing package / missing user id
(`payment_unfulfilled_events`, provider `stripe`, kind `topup`, reference = session id) BEFORE
returning 200; if that insert throws, the claim is released (release wrapped in try/catch) and
500 is returned so Stripe retries. `applyTopUp()` takes an optional `$referenceId` (default
unchanged = package id); the webhook passes the Stripe session id, and
`payments:unfulfilled --replay=stripe:<evt_id> --confirm` checks the ledger for that session id
before crediting (exactly-once). `fulfilSubscription()` untouched.

The webhook path now runs the same guard: `applyTopUp()` returns `false` (no credit) when a
non-empty reference (the Stripe session id) already exists for that user — checked under the
user row lock, so two events for the same session (e.g. `completed` + `async_payment_succeeded`)
credit once. Direct purchases pass no reference and keep the package-id fallback, so repeat
purchases and other users are unaffected. Replay overrides for rows that lost ids:
`payments:unfulfilled --replay=stripe:<evt> --user=<id> --package=<id> --confirm` (validated;
an invalid override fails and leaves the row pending).

## 8. IPN handler follow-ups (2026-12-21, second pass)

- **Set-password tokens are long-lived**: `auth.passwords.users.expire` = 4320 min (3 days, `SET_PASSWORD_TOKEN_EXPIRE_MINUTES`).
  `POST /api/set-password/resend` (public, throttle 5/min) re-sends the link with an identical response whether or not the
  address exists. A mail failure is recorded through the dead-letter path (`provider: system`, `event_kind: set_password_mail`,
  `reason: mail_failed`) so the link can be re-sent. A per-email limiter (3 per 10 minutes, `set-password-resend:{sha256}`) sits on top of the per-IP route throttle.
- **Empty `JVZOO_IPN_SECRET`**: the IPN endpoint refuses with **500** and alerts (never verifies against an empty secret).
- **IPN rate limiting**: `/api/jvzoo/ipn` has no route throttle — valid IPNs are unlimited; failed signatures are counted per IP
  (`jvzoo-ipn-bad:{ip}`, 1 h window), 429 after 30, and an alert fires at the 5th failure. `/api/stripe/webhook` is outside the
  `api` limiter (that limiter only applies to the authenticated group) and keeps its explicit `throttle:120,1`.
- **P1**: `/api/jvzoo/ipn` is exempt from `TrimStrings` / `ConvertEmptyStringsToNull` — cverify hashes the exact posted
  values, so trimming a padded `ccustname` turned a valid IPN into a 403.
- **P2**: a duplicate IPN whose stored row is still `received` after 5 minutes is alerted and reprocessed on the JVZoo retry
  (a crash between persist and process no longer loses the sale).
- **P7**: `cvendthru` is trusted only when the buyer's `ccustemail` matches that account's email; otherwise the email lookup
  wins (a buyer-supplied cvendthru cannot touch another account).
- **P5**: a duplicate-email race on SALE is re-resolved under a locking read and applied as an upgrade (the sale is never lost).
- **P3**: `payments:unfulfilled --replay=jvzoo:<key>` sets the dead-letter row to `replayed` only when the processor returns
  `processed`; unfulfillable events stay `pending`.
- **A product is a trial when `initial_days > 0`** (SALE expiry = now + `initial_days`); `renewal_days = null` means it never
  renews. Mode B = trial product (`initial_days: 7`, `renewal_days: null`) + a separate monthly product (`initial_days: 0`,
  `renewal_days: 30`). **A REBILLING trial product (trial that converts to monthly) MUST set `renewal_days = 30`** — a BILL
  on a product with `renewal_days = null` is still flagged `non_rebilling_product`, but it now renews for
  `config('jvzoo.default_renewal_days', 30)` so a paying customer is never locked out by the config mistake.
- **Grace days**: `grace_days` should be at least 3 (the live product 463081 uses 3) — JVZoo retries a failed rebill 3x over
  7 days, and the gate blocks only after expiry + grace. A SALE/BILL never shortens an existing later expiry.
- **Upsell**: a SALE carrying `cupsellreceipt` resolves the buyer from the original SALE event with that receipt (then
  `cvendthru`, then e-mail). **Tier rule**: a lower-tier SALE never downgrades a higher tier (`config('jvzoo.plan_tiers')`).
  **Expiry rule**: a SALE never shortens an existing later expiry. **BILL flags**: `non_rebilling_product` (renewal_days null)
  and `bill_for_other_product` (product is not the user's current one) go to the dead-letter table.
- **Account price**: `GET /api/user/profile` now returns `subscription: {source, product_id, price, currency, expires_at,
  suspended_at}` where `price` is the configured product price (`config('jvzoo.products.*.price')`), not `ctransamount`;
  `subscription_price_paid` is hidden from the API.
- **SPA**: `src/components/auth/SetPassword.tsx` (route `/set-password`), `src/components/Suspended.tsx` (shown on
  `subscription_expired` via the apiAdapter response interceptor + AuthContext `suspended`), and a “Set or reset your
  password” link on the sign-in page that calls `/api/set-password/resend`.

## 5. Secret handling

`JVZOO_IPN_SECRET` lives in the local `.env` only (gitignored); `.env.example` carries an empty
placeholder. Grep of the working tree and **all** git history (`git log --all -S <value>`) found
the secret in **no commit** — nothing to purge. The value was pasted into chat, so rotate it in
the JVZoo dashboard before launch and update `.env` + production `.env`.

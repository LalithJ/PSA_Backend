# JVZoo first sales — operations runbook

Branch `audit/post-merge-polish`. Everything here is read-only unless a step says
"writes". No production action without owner approval.

## 1. Inspect stored IPNs — `php artisan jvzoo:events` (read-only)

```bash
php artisan jvzoo:events                 # last 50 stored IPNs
php artisan jvzoo:events --limit=200     # more rows (max 500)
php artisan jvzoo:events --show=<event_key>   # one payload, ccustemail + cverify masked
```

Columns: `id`, `receipt` (ctransreceipt), `type` (ctransaction), `product` (cproditem),
`status`, `amount (as received)` (ctransamount — stored exactly as JVZoo sent it, 300 or
3.00), `received` (created_at).

Status values on `jvzoo_ipn_events`:

| status | meaning |
| --- | --- |
| `received` | persisted, not yet claimed (only transient; a row stuck here > 5 min is reclaimed on the next retry) |
| `processing` | claimed by a request; stuck > 10 min is reclaimed |
| `processed` | account updated (SALE/BILL/RFND/… applied) |
| `ignored` | verified but deliberately not applied (lower-tier SALE, unknown transaction type for a known product, cancel events) |
| `unknown_product` | cproditem not in `config/jvzoo.php` → dead-lettered |
| `unknown_plan` | product maps to a plan slug that does not exist → dead-lettered |
| `unfulfilled` | could not apply (e.g. missing buyer email) → dead-lettered |
| `invalid` | failed the strict shape check (see `error` column: `missing_field:<name>`, `invalid_transaction_type`, `invalid_product_id`, `invalid_amount`) → dead-lettered |
| `failed` | processing threw; dead-lettered (`processing_error`) |

First-sale checklist, in order:

1. `php artisan jvzoo:events` → the SALE for the Starter trial (`463081`) is there, status `processed`, amount as received.
2. `php artisan jvzoo:events --show=<event_key>` → payload looks right (product 463081, ctransamount 3.00 or 300, cverify masked).
3. `SELECT id,email,subscription_plan_id,subscription_product_id,subscription_expires_at,subscription_source,suspended_at FROM users WHERE email='buyer@example.com';` → plan starter, product 463081, expiry ≈ now + 7 days.
4. `php artisan payments:unfulfilled` → must be empty for this event. Any row there = something needed a human.
5. Buyer should have received the set-password email (token in `password_reset_tokens`, expiry 3 days).
6. When the upsell Pro (`470785`) arrives with `cupsellreceipt` = the Starter receipt → same user id, plan `pro`, product `470785`, expiry ≈ now + 30 days, still one user row.

## 2. Alerts — what each one means

Alerts go to `OPS_ALERT_EMAIL` (else `Log::error`, subject `[Payment unfulfilled] <provider> <kind> <reason>`).
Dead-letter rows live in `payment_unfulfilled_events` (`php artisan payments:unfulfilled`).

| reason | trigger | action |
| --- | --- | --- |
| `missing_ipn_secret` | `JVZOO_IPN_SECRET` empty; IPN answered 500 | set the secret in production `.env`, `php artisan config:cache`; JVZoo retries |
| `repeated_bad_signatures` | 5th failed cverify from one IP (429 after 30/h) | check JVZoo dashboard secret vs `.env`; verify the URL points at `/api/jvzoo/ipn`; ignore if it is an internet scanner |
| `stale_received_event` | a retry reclaimed a row stuck `received` > 5 min (crash between persist and process) | none if the event now shows `processed`; the sale was recovered |
| `stale_processing_event` | a retry reclaimed a row stuck `processing` > 10 min | none if now `processed`; a BILL is protected by `users.jvzoo_bill_event_key` from double-extension |
| `cvendthru_email_mismatch` | `cvendthru` pointed at an account whose email differs from `ccustemail` (buyer-controlled link parameter) | security signal. The id was ignored; the buyer got their own account. Look at the dead-letter metadata (`cvendthru_user_id`, `product_id`) and check for repeated attempts |
| `missing_field:<name>` | required field absent (`ctransaction`, `cproditem`, `cprodtype`, `ctransreceipt`, `ctransamount`, `ctranstime`, `ccustemail`) | compare with the JVZoo dashboard IPN test; if JVZoo changed shape, adjust the required list |
| `invalid_transaction_type` | `ctransaction` not SALE/BILL/RFND/CGBK/INSF/CANCEL-REBILL/UNCANCEL-REBILL | JVZoo added a new event type → add it to the allowlist and decide its semantics |
| `invalid_product_id` | `cproditem` not numeric | malformed/forged payload (verify passed only if it was genuinely signed) |
| `invalid_amount` | `ctransamount` not numeric | same |
| `unexpected_cprodtype` | alert only, event still processed — `cprodtype` not RECURRING/ONE_TIME | check the product type in JVZoo; add the value to `EXPECTED_CPRODTYPES` if legitimate |
| `unexpected_ctranspaymentmethod` | alert only, event still processed | same for payment method |
| `unknown_product` | product id not in `config/jvzoo.php` | add the product mapping, then replay |
| `unknown_plan` | product maps to a missing plan slug | fix `subscription_plans` or the config |
| `missing_email` | SALE without `ccustemail` | cannot create an account; find the buyer in the JVZoo dashboard |
| `processing_error` | processor threw | read the `error` column of the IPN row; fix, then replay |
| `non_rebilling_product` | BILL for a product with `renewal_days = null` | config mismatch: set `renewal_days = 30` on the product. The customer was still renewed for `default_renewal_days` |
| `bill_for_other_product` | BILL for a product that is not the user's current one (e.g. late Starter BILL after Pro upsell) | expected after an upsell — no action unless it repeats |
| `missing_webhook_secret` | Stripe webhook with `STRIPE_WEBHOOK_SECRET` empty → 500 + alert | set the secret; Stripe retries |
| `mail_failed` (`event_kind: set_password_mail`) | set-password mail failed | the buyer can use "resend link" on the sign-in page, or resend manually |

## 3. Replay

List first:

```bash
php artisan payments:unfulfilled
```

Replay one JVZoo event (dry-run first, then confirm):

```bash
php artisan payments:unfulfilled --replay=jvzoo:<event_id>           # dry-run
php artisan payments:unfulfilled --replay=jvzoo:<event_id> --confirm # writes
```

- `<event_id>` is the `event_key` shown by `jvzoo:events` (the dead-letter `event_id` column).
- The row flips to `replayed` **only** when the processor returns `processed`; `ignored`,
  `unknown_product`, `unknown_plan`, `unfulfilled` leave it `pending` (nothing was delivered).
- `cvendthru_email_mismatch` rows use `<event_key>:cvendthru` as `event_id` and are
  informational (not replayable — the main event was already processed).
- Stripe: `php artisan payments:unfulfilled --replay=stripe:<event_id> [--user=ID] [--package=ID] [--confirm]`.
  It checks the ledger (`credit_transactions.reference_id = session id`) before crediting.

## 4. Daily reconciliation (JVZoo sales report vs accounts)

Do this once a day during the launch window. Read-only.

1. Export/summarise yesterday's transactions from JVZoo Seller Dashboard (SALE, BILL, RFND,
   CGBK, INSF, CANCEL-REBILL) — receipt id, product, amount, email.
2. `php artisan jvzoo:events --limit=500` → filter `received` = yesterday. Every JVZoo row
   should appear (the event_key is `sha256(receipt|type|time)`; compare on receipt + type).
3. For each JVZoo transaction check:
   - row exists, status is `processed` (or `ignored` for an expected lower-tier / cancel);
   - `php artisan payments:unfulfilled` has no row for that receipt;
   - `users` row exists with the expected plan/product/expiry (SALE 7d trial, BILL +30d,
     Pro upsell 30d, RFND/CGBK/INSF → `suspended_at` set only if the product is current).
4. Count check: number of JVZoo SALE/BILL rows == number of `processed` rows for those
   receipts; any JVZoo row with no stored IPN → ask JVZoo to resend the IPN (dashboard) or
   replay from the dead-letter list; any stored IPN with no JVZoo row → investigate
   (forged signature or test IPN).
5. Record: date, counts by type, discrepancies, actions.

Quick SQL for the day (replace the date):

```sql
SELECT receipt, transaction_type, product_id, status, error,
       JSON_UNQUOTE(JSON_EXTRACT(payload, '$.ctransamount')) AS amount,
       created_at, processed_at
FROM jvzoo_ipn_events
WHERE created_at >= '2026-12-22 00:00:00' AND created_at < '2026-12-23 00:00:00'
ORDER BY id;
```

## 5. Production steps + SQL for the new migrations

Pending migrations on this branch: `2026_12_22_000001_create_credit_holds_table`,
`2026_12_22_000002_add_jvzoo_bill_event_key_to_users` (plus `2026_12_21_000004`–`000008`
if not yet applied; see `docs/JVZOO_LAUNCH_PREP.md` §6).

Preferred: `php artisan migrate --force` (takes the maintenance-free path; back up first).

Manual SQL (if not using artisan):

```sql
-- 2026_12_22_000001_create_credit_holds_table
CREATE TABLE `credit_holds` (
  `id` BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
  `user_id` BIGINT UNSIGNED NOT NULL,
  `wallet` VARCHAR(16) NOT NULL DEFAULT 'reveal',
  `source` ENUM('monthly','topup') NOT NULL,
  `amount` INT NOT NULL,
  `status` ENUM('held','captured','released') NOT NULL DEFAULT 'held',
  `holdable_type` VARCHAR(255) NOT NULL,
  `holdable_id` BIGINT UNSIGNED NOT NULL,
  `reference_id` VARCHAR(255) NULL,
  `description` VARCHAR(255) NULL,
  `credit_transaction_id` BIGINT UNSIGNED NULL,
  `release_transaction_id` BIGINT UNSIGNED NULL,
  `expires_at` TIMESTAMP NULL,
  `captured_at` TIMESTAMP NULL,
  `released_at` TIMESTAMP NULL,
  `created_at` TIMESTAMP NULL,
  `updated_at` TIMESTAMP NULL,
  PRIMARY KEY (`id`),
  KEY `credit_holds_holdable_type_holdable_id_index` (`holdable_type`,`holdable_id`),
  KEY `credit_holds_status_expires_at_index` (`status`,`expires_at`),
  KEY `credit_holds_user_id_status_index` (`user_id`,`status`),
  CONSTRAINT `credit_holds_user_id_foreign` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2026_12_22_000002_add_jvzoo_bill_event_key_to_users
ALTER TABLE `users`
  ADD COLUMN `jvzoo_bill_event_key` VARCHAR(64) NULL AFTER `subscription_product_id`;

-- record both in the migrations table (one batch)
SET @b := (SELECT IFNULL(MAX(`batch`), 0) + 1 FROM (SELECT `batch` FROM `migrations`) AS m);
INSERT INTO `migrations` (`migration`, `batch`) VALUES
  ('2026_12_22_000001_create_credit_holds_table', @b),
  ('2026_12_22_000002_add_jvzoo_bill_event_key_to_users', @b);
```

Rollback:

```sql
ALTER TABLE `users` DROP COLUMN `jvzoo_bill_event_key`;
DROP TABLE `credit_holds`;
DELETE FROM `migrations` WHERE `migration` IN (
  '2026_12_22_000001_create_credit_holds_table',
  '2026_12_22_000002_add_jvzoo_bill_event_key_to_users'
);
```

(`php artisan migrate:rollback --step=2` does the same.)

Also required on production: `php artisan schedule:run` every minute (cron) so
`email-scraper:reconcile` and `search-jobs:run` run; `JVZOO_IPN_SECRET`,
`OPS_ALERT_EMAIL`, `STRIPE_WEBHOOK_SECRET` set in `.env`; `config:cache` after.

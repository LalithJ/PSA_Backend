# Reveal credit holds (two-phase reveal) — 2026-12-22

Branch `audit/post-merge-polish` — no production actions taken.

## Problem

The email/phone reveal for an unenriched contact was a **client-driven two-step**:

1. `POST /api/people/{id}/reveal` with no value on the person → `202 scraper_triggered`
   + an `email_scraper_jobs` row, **no credit charged**;
2. the SPA polls `/api/emailscraper/jobs/{uuid}/progress` and, on `completed`, sends a
   second `POST .../reveal` which charges 1 credit and unlocks the value.

Consequences (verified against the code):

- **1 credit could start unlimited background jobs** — `processDiscovery()` only checked
  `availableCredits >= cost`, never deducted; the duplicate guard is per user+person+type.
- **Closed tab = unpaid work** — if the browser never sent the finalize call, the worker's
  result was never charged (and never revealed).
- **No server-side flow** (AI campaigns / any background caller) could finalize a reveal.

The external worker (`M:\Projects\python\emailscraper\email_scraper.py`, lives on the server)
polls `email_scraper_jobs` **directly in MySQL** and marks `completed` (after writing
`people.email` / `people.phone` as a JSON array) or `failed`. It knows nothing about credits
and calls no Laravel endpoint.

## Design — hold → capture | release

Two-phase reservation, server-owned, with the SPA finalize kept as a fast path:

| Step | When | Effect |
|---|---|---|
| **Hold** | `processDiscovery()` creates the job (same DB transaction) | 1 credit leaves the wallet (monthly first, then topup) → ledger `reveal_credit_deduction` (`reference_id = job_uuid`) + `credit_holds` row `status=held`, `source=monthly\|topup`, `expires_at = now + REVEAL_HOLD_TTL_MINUTES` (default 15) |
| **Capture** | job `completed` AND the person now has a value | hold → `captured`; no wallet movement; `revealed_contacts` + `my_contacts` written (same rows the UI path writes) |
| **Release** | job `failed`, or `completed` but no value, or hold expired while the job is still `pending`/`processing`, or the reveal already exists | hold → `released`; amount refunded to the **same wallet** recorded in `source`; ledger `reveal_credit_refund` (`reference_id = job_uuid`); stuck jobs are marked `failed` (`timed out waiting for enrichment`) |

Who captures/releases:

- **SPA finalize** (`POST .../reveal` when the value exists) — if an open hold exists for
  this user+person+type it is **captured instead of charging again**; if the reveal already
  exists, any open hold is released. Duplicate finalize → `Contact already revealed.`, no charge.
- **`email-scraper:reconcile`** (scheduled every minute, `withoutOverlapping`) — the
  no-browser backstop: captures completed jobs, releases failed / empty / timed-out ones.
  Idempotent: locks the user row then the hold row (same lock order as `processReveal`),
  acts only on holds still `held`.

Ledger decision: reuse the existing `credit_transactions` enum values
(`reveal_credit_deduction` for the hold, `reveal_credit_refund` for the release) — no
`ALTER TABLE` on the enum in production. The hold itself lives in `credit_holds`, so a
pending hold is distinguishable from a consumed deduction (`status=held` vs `captured`).
`reference_id` is the `job_uuid` on both rows, so hold and refund pair up.

## Files

- `database/migrations/2026_12_22_000001_create_credit_holds_table.php`
- `app/Models/CreditHold.php`
- `app/Services/CreditService.php` — `hold()`, `captureHold()`, `releaseHold()`
- `app/Services/ContactRevealService.php` — `hasContactValue()`, `createRevealRecords()`
  (extracted from the controller so the reconciler writes identical rows)
- `app/Http/Controllers/Api/ContactRevealController.php` — discovery holds; finalize captures
- `app/Console/Commands/ReconcileEmailScraperJobs.php` — `email-scraper:reconcile`
- `config/credits.php` — `REVEAL_HOLD_TTL_MINUTES` (default 15)
- `routes/console.php` — schedules `email-scraper:reconcile` every minute
- `tests/Feature/RevealHoldTest.php` (10 tests)

## Production SQL (if not using `php artisan migrate --force`)

```sql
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

INSERT INTO `migrations` (`migration`, `batch`)
VALUES ('2026_12_22_000001_create_credit_holds_table', (SELECT IFNULL(MAX(`batch`), 0) + 1 FROM (SELECT `batch` FROM `migrations`) AS m));
```

Rollback: `DROP TABLE credit_holds;` + delete the `migrations` row.

## Deploy / ops notes

- The scheduler must run every minute (`php artisan schedule:run` via cron, or
  `php artisan schedule:work` in dev) for the reconciler. Without it, closed-tab reveals
  stay held until someone finalizes them or the process is restarted with the scheduler.
- The worker writes to `psa_backend` (its own DB creds, from the server copy). The
  reconciler reads the same Laravel DB — no worker change is required.
- **Secret hygiene (owner action):** the pulled `email_scraper.py` contains a hardcoded
  Prospeo key, an Anysite token and the DB password. Rotate all three and move them to env
  vars before that copy is used anywhere. Do not commit the script.
- Pre-existing rows in `email_scraper_jobs` have no holds (feature predates them) — the
  reconciler ignores them.
- Optional later: dedicated ledger enum values (`reveal_credit_hold` / `reveal_credit_hold_release`)
  if reporting needs to separate holds from consumed deductions.

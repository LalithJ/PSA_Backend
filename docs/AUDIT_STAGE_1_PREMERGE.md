# Audit — Stage 1 pre-merge notes (branch `audit/stage-1-critical-fixes`) — agent007

Companion to `docs/AUDIT_REMEDIATION_STAGE_1.md`. Covers the production schema SQL,
rollback notes and the `.env` deploy checklist for the Stage 1 changes.

## 1. Production SQL (manual operator execution, run BEFORE deploy)

Both statements are additive and nullable — no data rewrite, no table lock beyond the
metadata change on `export_requests`.

```sql
-- 1) Stripe webhook idempotency claim (new table)
CREATE TABLE IF NOT EXISTS `stripe_processed_events` (
  `event_id`     VARCHAR(255) NOT NULL,
  `type`         VARCHAR(255) NULL,
  `processed_at` TIMESTAMP    NULL,
  `created_at`   TIMESTAMP    NULL,
  `updated_at`   TIMESTAMP    NULL,
  PRIMARY KEY (`event_id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci;

-- 2) Private storage path for generated export files
ALTER TABLE `export_requests`
  ADD COLUMN `file_path` VARCHAR(255) NULL AFTER `download_url`;

-- 3) Mark the two migrations as applied (single new batch)
SET @b := (SELECT IFNULL(MAX(`batch`), 0) + 1 FROM `migrations`);
INSERT INTO `migrations` (`migration`, `batch`) VALUES
  ('2026_12_21_000001_create_stripe_processed_events_table', @b),
  ('2026_12_21_000002_add_file_path_to_export_requests_table', @b);
```

Verify:

```sql
SHOW CREATE TABLE `stripe_processed_events`;
SHOW COLUMNS FROM `export_requests` LIKE 'file_path';
SELECT `migration`, `batch` FROM `migrations`
 WHERE `migration` LIKE '2026_12_21_%';
```

Alternative: if the deploy runs `php artisan migrate --force` itself, skip steps 1–3 —
the two migrations are the exact same DDL.

### Rollback

```sql
ALTER TABLE `export_requests` DROP COLUMN `file_path`;
DROP TABLE IF EXISTS `stripe_processed_events`;
DELETE FROM `migrations`
 WHERE `migration` IN (
   '2026_12_21_000001_create_stripe_processed_events_table',
   '2026_12_21_000002_add_file_path_to_export_requests_table');
```

Rollback notes:

- Dropping `file_path` orphans any export file created after the deploy (the file stays on
  the private disk under `storage/app/private/exports/` but the API can no longer locate it).
  Rows created before the deploy already have `file_path = NULL` and are unaffected.
- Dropping `stripe_processed_events` removes the webhook idempotency guard: Stripe retries
  would then credit twice. Only roll back together with the application code.
- `exports:prune` (scheduled) deletes files + rows older than 7 days; it is a no-op for rows
  with `file_path = NULL`.

## 2. `.env` deploy checklist

| Key | Required | Notes |
| --- | --- | --- |
| `STRIPE_WEBHOOK_SECRET` | **required** | Read by `config/cashier.php` → `cashier.webhook.secret`. Without it every webhook fails signature verification (400) and no credit/plan is applied. Must match the signing secret of the Stripe endpoint pointing at `/api/stripe/webhook`. |
| `STRIPE_WEBHOOK_TOLERANCE` | optional | Defaults to 300 s. |
| `STRIPE_KEY` / `STRIPE_SECRET` | required for checkout | Cashier client (now resolved lazily — missing keys no longer break non-payment routes). |
| `STRIPE_CURRENCY` | optional | Default `usd`. |
| `FRONTEND_URL` | **required** | Base for Stripe success/cancel redirects (`config/stripe.php` → `base_url`; falls back to `APP_URL`, then `http://localhost`). |
| `STRIPE_SUCCESS_URL` / `STRIPE_CANCEL_URL` | optional | Default `/credits`. |
| `STRIPE_SUCCESS_URL_SUBSCRIPTION` / `STRIPE_CANCEL_URL_SUBSCRIPTION` | optional | Default `/plans`. |
| `STRIPE_SUCCESS_URL_ABSOLUTE` / `STRIPE_CANCEL_URL_ABSOLUTE` (+ `_SUBSCRIPTION`) | optional | New (M4). Absolute overrides; when empty, `FRONTEND_URL + path` is used. |
| `CORS_ALLOWED_ORIGINS` | **required in prod** | New (M9). Comma-separated list, e.g. `https://app.example.com,https://www.example.com`. Defaults to `http://localhost:3000,http://localhost:3001` — a production deploy that omits it will block the SPA. |
| `SEARCH_JOBS_PROVIDER_TOKEN` (or `SCRAPER_INTERNAL_TOKEN`) | **required** | New (M9): the hard-coded `devkey123` fallback was removed (`config/searchjobs.php` → `token`). Empty token ⇒ provider calls are rejected. |
| `PROVIDER_SERVICE_TOKEN` (or `API_LAYER_INTERNAL_TOKEN`) | **required** | Token for the Python provider service (`config/searchjobs.php` → `provider_service_token`). |
| `SEARCH_JOBS_BASE_URL`, `PROVIDER_SERVICE_BASE_URL`, `SEARCH_JOBS_PROVIDER_TIMEOUT`, `PROVIDER_SERVICE_TIMEOUT` | as before | Unchanged defaults (`127.0.0.1:9800`, `127.0.0.1:9900`, 15 s). |
| `SEARCH_JOBS_PROVIDER_CLIENT` | optional | Defaults to `PythonProviderServiceClient`. |
| `SEARCH_JOBS_STALE_AGE` | optional | Default 3600 s — fence for stuck active jobs. |

Operational after deploy:

- `storage/app/private/exports/` must be writable by the web user (exports now use the private
  `local` disk, not `public`).
- Schedule `exports:prune` (already registered in `routes/console.php`) — requires a running
  scheduler/cron.

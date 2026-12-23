# Audit — Stage 1 pre-merge notes (branch `audit/stage-1-critical-fixes`) — agent007

Companion to `docs/AUDIT_REMEDIATION_STAGE_1.md`. Covers the production schema SQL,
rollback notes, the `.env` deploy checklist, the C3 export-download contract, the C1
stale-claim runbook and the production rollout order.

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
| `STRIPE_WEBHOOK_SECRET` | **required** | Read by `config/cashier.php` → `cashier.webhook.secret`. When it is empty/unset the webhook refuses every request with a **500** and alerts (never verifies against an empty key — stripe-php would accept a forged signature computed with an empty key), so no credit/plan is applied. Must match the signing secret of the Stripe endpoint pointing at `/api/stripe/webhook`. An invalid signature on a configured secret is a 400. |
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
| `SEARCH_JOBS_STALE_AGE` | optional | Default 2400 s (above provider JOB_MAX_WAIT_SEC=1800 s) — fence for stuck active jobs. |

Operational after deploy:

- `storage/app/private/exports/` must be writable by the web user (exports now use the private
  `local` disk, not `public`).
- Schedule `exports:prune` (already registered in `routes/console.php`) — requires a running
  scheduler/cron.
- CORS now exposes `Content-Disposition` (`config/cors.php`) so the SPA can read the export
  filename when it is cross-origin.

## 3. C3 — export download contract (Bearer + Blob; **frontend change required**)

**Chosen option: default (Bearer + Blob).** `GET /api/exports/{id}/download` stays behind
`auth:sanctum` with the owner check, the 7-day `410` expiry and streaming from the private
`local` disk — the backend contract is unchanged. The breaking change is on the client side
and is fixed in the SPA.

- `store()` / `index()` return `downloadUrl` = `route('exports.download', ['id' => $id])` →
  `https://<api-host>/api/exports/{uuid}/download` (an absolute URL, no query string).
- `ExportController::download()` requires `Authorization: Bearer <token>`, scopes the lookup
  to `user_id = auth()->id()` (foreign id ⇒ 404), returns `410` when `created_at` is older
  than 7 days, `404` when the file is missing, and otherwise `Storage::disk('local')->download($file_path, "export.{$ext}")`
  (`Content-Disposition: attachment; filename=export.csv|pdf|xlsx`).

Changed files:

- `M:\Projects\React\people-search-vite\src\components\ExportManager.tsx`
  — `downloadExport()` fetches `downloadUrl` with `Authorization: Bearer <auth_token>`,
  converts the response to a `Blob`, names it from `Content-Disposition`
  (`filename*=UTF-8''…` or `filename=…`, fallback `export.<csv|xlsx|pdf>`), triggers the
  browser download via an object URL and revokes it afterwards. `401` → "session has
  expired", `403` → "no permission", `410` → "export has expired", `404` → "file not found";
  any other status → "Download failed (HTTP n)". The POST `/api/exports` call is unchanged.
- `M:\Projects\React\people-search-vite\src\components\__tests__\ExportManager.test.tsx` (new)
  — 7 vitest cases: Bearer header + Blob download, `filenameFromDisposition` parsing, and
  the 401/403/410 error paths.
- `psb/config/cors.php` — `exposed_headers => ['Content-Disposition']`.
- `psb/tests/Feature/ExportFeatureTest.php` — new
  `test_owner_download_exposes_content_disposition_filename`; the existing tests already pin
  owner download (200), unauthenticated (401), other user (404), expired (410).

**Deploy coordination:** `people-search-vite` is **not a git repository** (no VCS, no
commit — the edit exists only in that working copy at `M:\Projects\React\people-search-vite`).
Deploy the backend and the rebuilt SPA **together**: with the new backend and the old SPA,
the browser link-click download returns `401`; with the new SPA and the old backend the
`Authorization` header is simply ignored. `npm run build` (tsc + vite) still reports 4
pre-existing `TS2367` errors in `src/components/Search.tsx` — unrelated to this change;
`ExportManager.tsx` compiles clean. Frontend suite: 35 passed (4 files), exit 0.

Why not signed URLs: they would let the existing `<a href>` keep working with zero frontend
deploy, but they add a second, unauthenticated-by-cookie access path to PII and a second
route to audit; the Bearer flow keeps a single authenticated contract. Left as a fallback if
the SPA cannot be deployed with the backend.

SPA build status (2026-12-21): `npm run build` is `tsc -b && vite build` and **fails** on 4
pre-existing `TS2367` errors in `src/components/Search.tsx` (narrowing of
`'pending' | 'running'` against `'completed'`/`'failed'`) — unrelated to this change and left
untouched. `vite build` on its own **succeeds** (17.7 s) and was run: `dist/` now holds
`assets/index-DS6A7YtZ.js` + `assets/index-hKlUQlVT.css` (the new bundle contains the
Bearer+Blob download code). The previous `dist/` is backed up at
`M:\Projects\React\_backups\people-search-vite-2026-12-21\dist_pre_2026-12-21`, together
with copies of `ExportManager.tsx` and `ExportManager.test.tsx` (that directory has no git
history, so these copies are the only backup until version control is added). Deploying the
SPA therefore means uploading the new `dist/` — not running `npm run build` until the
`TS2367` errors are fixed.

## 4. C1 — stale webhook claim (operational runbook)

`StripeWebhookController::claimEvent()` inserts `event_id` with `insertOrIgnore(...) === 1`;
`releaseEvent()` is only reachable after a successful claim, so a failed fulfilment is only
released by the request that inserted the row (duplicates return 200 and never release; a
second in-flight request cannot release another request's row). `applyTopUp()` /
`applySubscription()` run inside `DB::transaction`, so release + Stripe retry cannot
double-credit.

Edge case (not rewritten here — logic unchanged): if the PHP process dies (OOM, kill,
deploy) **between** the claim insert and the fulfilment commit, the row stays forever and
every later Stripe retry is answered `{"received":true,"duplicate":true}` — the event is
silently never fulfilled. Claims have no lease/expiry.

Inspect stuck claims (rows whose `processed_at` is NULL, or old rows with a matching
`created_at` — `processed_at` is written at claim time, so age is the signal):

```sql
-- list claims older than 15 minutes (crashed in-flight deliveries)
SELECT `event_id`, `type`, `processed_at`, `created_at`
  FROM `stripe_processed_events`
 WHERE `created_at` < (NOW() - INTERVAL 15 MINUTE)
 ORDER BY `created_at` DESC
 LIMIT 50;
```

Safe manual recovery (only after confirming the event was **not** fulfilled — check the
user's `credit_transactions` / `subscription_plan_id` against the Stripe event first, and
delete the single row, not the table):

```sql
-- 1) inspect the event in the Stripe dashboard (amount, metadata.user_id, session id)
-- 2) confirm no credit_transactions row exists for that payment
-- 3) release the claim so Stripe's retry (or "Resend" in the dashboard) can fulfil it
DELETE FROM `stripe_processed_events`
 WHERE `event_id` = 'evt_...'
   AND `created_at` < (NOW() - INTERVAL 15 MINUTE);
```

Post-merge follow-up (logged, not done): give the claim a lease — e.g. treat rows older
than N minutes as reclaimable (`UPDATE … SET processed_at = NULL` / delete-then-reinsert on
retry), or store a `claimed_at` + `lease_expires_at` pair and let the controller re-claim
expired leases. Must be paired with idempotent fulfilment (per-session credit guard) before
enabling automatic recovery.

## 5. Production rollout order (strict)

1. **Backup DB, then apply the manual SQL** from §1 (`stripe_processed_events`,
   `export_requests.file_path`, the two `migrations` rows) and run the verification queries.
   Confirm `php artisan migrate:status` shows both `2026_12_21_*` migrations as `Ran`.
2. **Verify `.env` and rebuild config**: `STRIPE_WEBHOOK_SECRET`, `STRIPE_KEY`/`STRIPE_SECRET`,
   `FRONTEND_URL`, `CORS_ALLOWED_ORIGINS`, `SEARCH_JOBS_PROVIDER_TOKEN` (or
   `SCRAPER_INTERNAL_TOKEN`), `PROVIDER_SERVICE_TOKEN` (or `API_LAYER_INTERNAL_TOKEN`),
   `STRIPE_SUCCESS_URL*`/`STRIPE_CANCEL_URL*` (or the `_ABSOLUTE` variants). Then
   `php artisan config:cache` (and `route:cache`/`view:cache` if the deploy uses them).
   A stale cached config is the usual cause of "the env var is set but the app ignores it".
   `CORS_ALLOWED_ORIGINS` is split on commas, each entry trimmed, empty entries dropped
   (`config/cors.php`), so `a, ,b` is fine — but entries are **not** normalised: write each
   origin **without a trailing slash** (`https://app.example.com`, not
   `https://app.example.com/`). Browsers send `Origin` without a trailing slash, so a
   trailing-slash entry silently fails to match and the SPA gets a CORS error.
3. **Filesystem + scheduler**: confirm `storage/app/private/exports/` exists and is writable
   by the web user, and that the scheduler/cron runs `php artisan schedule:run` every minute
   with `exports:prune` registered (`php artisan schedule:list`).
4. **Deploy the backend and the rebuilt frontend together** (C3 is a breaking client change
   — §3). Clear `bootstrap/cache/config.php` if step 2 ran before the new code landed.
5. **Smoke-test** (all five):
   - CORS: preflight/actual request from the production origin returns
     `Access-Control-Allow-Origin` and `Access-Control-Expose-Headers: Content-Disposition`.
   - Provider search: a `POST /api/people/search` creates/reuses a `search_jobs` row and the
     attempt reaches the provider service (no 401 from the removed `devkey123` default).
   - Stripe webhook: a signed `checkout.session.completed` credits once; replaying the same
     event id returns `{"duplicate":true}` and credits nothing.
   - Export download: owner gets `200` with `Content-Disposition: attachment; filename=export.csv`;
     a second user gets `404`; an 8-day-old export gets `410`; no bearer token gets `401`.
   - Export list: `GET /api/exports` returns rows with `downloadUrl` and the file downloads
     from the SPA button (Bearer + Blob path).

## 6. Other pre-merge notes

- `phpunit.xml`: removed the duplicate `<env name="DB_DATABASE" value=":memory:"/>` line.
  It was dead (the earlier forced `people_search_gui_test` entry wins) and misleading; the
  suite still runs against `people_search_gui_test` (verified: `DB::connection()->getDatabaseName()`
  = `people_search_gui_test`, `APP_ENV=testing`).
- `tests/TestCase.php`: the per-test wipe now throws unless `APP_ENV=testing` **and** the
  connection database name ends with `_test` (expected `people_search_gui_test`); both
  branches verified by negative runs.
- `d86c659` (`composer.lock`): only the `content-hash` (4d683e6 → b1d0d6f), the phpdotenv
  source/dist URL rename (`vlucas/phpdotenv` → `phpdotenv/phpdotenv`, same reference
  `955e7815`) and no package version changes. `maatwebsite/excel` remains `3.1.69`
  (satisfies `^3.1`); `composer validate` reports `./composer.json is valid`.
- Deferred (unchanged from Stage 1): M3 (`User::$appends` per-serialization COUNT(*)),
  C1 lease recovery (§4), `repomix-output.xml` deletion left unstaged in the working tree,
  and the 4 pre-existing `TS2367` errors in `people-search-vite/src/components/Search.tsx`
  (they block `npm run build`, not `vite build`).

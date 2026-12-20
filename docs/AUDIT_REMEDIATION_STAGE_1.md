# Audit Remediation — Stage 1 (Critical) — v1.0 — agent007

Branch: `audit/stage-1-critical-fixes` · Base: `main` @ `b5545cd`

## Scope delivered

| ID | Fix | Files |
|---|---|---|
| C1 | Stripe webhook idempotency + payment gate | `StripeWebhookController`, migration `stripe_processed_events` |
| C2 | `my-contacts` per-type reveal gate | `PeopleController::myContacts()` |
| C3 | Private export lifecycle (UUID name, ownership, download, expiry, prune) | `ExportController`, `ExportRequest`, `PruneExports`, migration `export_requests.file_path`, `routes/api.php`, `routes/console.php` |
| H7 | Login user-enumeration fix | `AuthController::login()` |
| — | Test harness isolation (pre-existing 85-failure baseline) | `tests/TestCase.php` |

## Decisions

- **C1 claim model**: `stripe_processed_events.event_id` is the PRIMARY KEY; the webhook
  claims via `insertOrIgnore` before fulfilment, releases the claim on any fulfilment
  exception, and returns 500 so Stripe retries. Duplicate deliveries return 200 `{duplicate:true}`.
- **C1 payment gate**: only `payment_status === 'paid'` is fulfilled. `checkout.session.completed`
  with an unpaid session is acknowledged without crediting; `checkout.session.async_payment_succeeded`
  is handled too.
- **C2 masking choice**: unrevealed values are returned as `null` (same contract as
  `search`/`show`), not partially masked, so no part of the PII leaks.
- **C3 storage**: private `local` disk (`storage/app/private/exports/`), filename
  `export_<uuid>.<ext>`, ownership row in `export_requests` (`file_path` column added),
  authenticated `GET /api/exports/{id}/download` (404 for non-owner), 7-day expiry → 410,
  `exports:prune` scheduled daily.
- **A1 audit finding refuted**: `export_requests` already exists in migration
  `0001_01_01_000004`; no new table was needed.
- **Test harness**: every test class builds its own schema in `setUp()` and leaves tables
  behind. `tests/TestCase.php` now wipes the test DB before each test, removing the
  pre-existing FK/collision failures (initial run: 85 failed; after the harness fix:
  24 failed / 96 passed, all pre-existing test-schema drift and retired-route tests).

## Verification

- Targeted suite (Stripe, MyContacts, Auth, Export): **24 passed / 113 assertions**.
- Full suite: **109 passed / 23 failed / 436 assertions** (baseline before changes:
  96 passed / 24 failed). No new failures; the previously flaky MyContacts ordering test
  now passes.
- Migrations: `migrate:fresh --env=testing` + rollback of the 2 new migrations verified.

## Remaining risks / deferred

- Pre-existing 23 failures are test-schema drift (e.g. `experience.current` missing from
  hand-built schemas) and retired-route tests; out of Stage 1 scope.
- C1: sessions with `payment_status = no_payment_required` (100% coupon) are not fulfilled;
  no coupons are configured today.
- C3: `GET /api/exports` (`index`) is still dangling — handled in Stage 2 (H1).
- H5 (export validation + CSV formula injection) is Stage 2.

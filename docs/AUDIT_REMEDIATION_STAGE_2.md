# Audit Remediation — Stage 2 (High) — v1.0 — agent007

Branch: `audit/stage-1-critical-fixes` · Base: `main` @ `b5545cd` · Stage 1: `11e3141`

## Scope delivered

| ID | Fix | Files |
|---|---|---|
| H1 | Retired dead routes (`/connections*`, `/people/suggestions/connections`); implemented `GET /api/exports` index | `routes/api.php`, `ExportController::index()` |
| H2 | Provider `start()` failure removes the unstarted job/attempt so the permanent fingerprint dedup is not poisoned | `SearchJobService::createAttempt()` |
| H3 | Provider HTTP (`results`, `acknowledge`) moved outside the DB transaction/row lock | `SearchJobRunner::consumeCompleted()`, `finalizeFailure()` |
| H4 | `config/stripe.php` redirect defaults + absolute-override keys | `config/stripe.php` |
| H5 | Export validation (data required/min:1, format whitelist) + CSV formula-injection guard + empty-PDF template guard | `ExportController`, `exports/template.blade.php` |
| H6 | Short location codes match BOTH US-state and country interpretations (`in` → Indiana + India, `de` → Delaware + Germany, …) | `PeopleController::buildLocationQuery()` |
| H8 | `EmailScraperJob::leads()` joins on `job_uuid` instead of `scraper_job_id` | `EmailScraperJob` |

## Decisions

- **H1**: Connection routes retired rather than adding a `connections` table — no migration/UI
  contract exists and `getSuggestedConnections` was never implemented. `GET /api/exports`
  was implemented (the route existed and the export lifecycle from C3 now provides the data).
- **H2**: on `provider->start()` failure the attempt and job rows are deleted and the exception
  rethrown. Deleting (rather than marking failed) is required because the owner rule is
  permanent all-status dedup: a `failed` row would still be reused forever.
- **H3**: `results()` is fetched before the transaction; the transaction only locks the job row,
  re-checks terminal, imports and finalizes; `acknowledge()` runs after commit. Two concurrent
  finalizers may both fetch results (read-only) but only one imports.
- **H5**: values starting with `=`, `+`, `-`, `@`, tab or CR (also after leading spaces) are
  prefixed with `'`. Phone numbers beginning with `+` are therefore exported as `'+...`.
- **H6**: both candidates are added to the same OR-group so an ambiguous code matches either
  location instead of the state table shadowing the country.

## Verification

- Targeted Stage 2 suite: **31 passed / 131 assertions** (SearchJobServiceDedup, SearchJobRealtimePoll,
  Export, SearchLimit, EmailScraperJobLeads, StripeConfigDefaults).
- SearchUsageLimitFeatureTest: **10 passed** after adding the missing `experience.current` /
  `education.start_date` columns to its hand-built schema.
- Full suite (before the SearchUsageLimit schema fix): **124 passed / 17 failed / 490 assertions**
  — no new failures vs. baseline (24 failed / 96 passed). Remaining 17 are pre-existing stale
  tests: LeadsStatusSchemaTest (SQLite pragma on MySQL), ScraperJobDedupTest (8, no `search_jobs`
  table in its schema), ScraperJobListTest (4, retired `/api/scraper-jobs` routes).

## Remaining risks / deferred

- LeadsStatusSchemaTest / ScraperJobDedupTest / ScraperJobListTest are stale relative to the
  current architecture; they are candidates for retirement/rewrite in a test-cleanup pass.
- Stage 3 (Medium/Low: M1–M11, L1–L4, A2 rate limiting) still pending.

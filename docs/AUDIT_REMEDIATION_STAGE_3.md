# Audit Remediation — Stage 3 (Medium/Low) — v1.0 — agent007

Branch: `audit/stage-1-critical-fixes` · Base: `main` @ `b5545cd`
Stage 1: `11e3141` · Stage 2: `ae18c2c`

## Scope delivered

| ID | Fix | Files |
|---|---|---|
| M1 | `search_jobs.started_at` set at creation; `result_count` set on finalize; attempt `status`/`started_at`/`completed_at` maintained | `SearchJobService`, `SearchJobRunner` |
| M2 | Removed debug `count()` + raw SQL/bindings logging from the local-search hot path | `PeopleController` |
| M4 | Stripe client resolved lazily on first payment use (no eager `Cashier::stripe()` in constructors) | `TopUpService`, `SubscriptionService` |
| M5 | Plan slug validated against the DB catalog; `billing` (monthly/annual) passed through; null checkout URL now reports `payment_configured=false` + message | `UserController`, `TopUpService`, `SubscriptionService` |
| M6 | Date normalisation only for columns the model actually casts to date/datetime (free-text dates preserved); `social_profiles` mapped | `PromotedDataImporter` |
| M7 | Removed N+1 queries in `buildPrompt()` (one `whereIn` per relation) | `MessageGenerationService` |
| M8 | Analytics buckets follow the requested range (7/30/90/365); top positions aggregated in DB; dead computations removed | `AnalyticsController` |
| M9 | Removed `devkey123` token fallback; CORS origins from `CORS_ALLOWED_ORIGINS` env | `config/searchjobs.php`, `config/cors.php` |
| M10 | `safeAck()` reports swallowed exceptions | `SearchJobRunner` |
| M11 / L3 | Unique-violation detection uses the driver error code only (no message string match, no undefined index) | `SearchJobService` |
| L1 | `limit` clamped to 1..200 on search history | `SearchHistoryController` |
| L2 | `/api/user/credits` includes the AI-gen wallet fields | `routes/api.php` |
| L4 | `maatwebsite/excel` pinned to `^3.1` (installed 3.1.69) | `composer.json` |
| A2 | Rate limiting on `login` / `register` (10/min) and the Stripe webhook (120/min) | `routes/api.php` |

## Deferred

- **M3** (`User::$appends` triggers 2 `COUNT(*)` per user serialization): removing or caching the
  `remaining_searches` / `remaining_daily_searches` appends changes the user JSON contract and
  needs a product decision on staleness. Left unchanged and documented.

## Verification

- Targeted Stage 3 tests: `PromotedDataImporterTest` (1), `AnalyticsFeatureTest` (2),
  `AuthRegistrationTest` (7, incl. rate-limit and AI-wallet credits), plus
  `MessageFeatureTest` / `PlanFeatureTest` / `TopUpFeatureTest` / `StripeCheckoutWebhookTest` /
  `SearchJob*` regression runs (52 passed).
- Full suite: **133 passed / 13 failed / 531 assertions** (baseline before remediation:
  96 passed / 24 failed). No new failures. The 13 remaining failures are pre-existing stale
  tests: `LeadsStatusSchemaTest` (1, SQLite pragma on MySQL), `ScraperJobDedupTest` (8, no
  `search_jobs` table in its schema), `ScraperJobListTest` (4, retired `/api/scraper-jobs` routes).

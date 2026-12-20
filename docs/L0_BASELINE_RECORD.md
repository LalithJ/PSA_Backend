# L0 — Baseline Lock Record (Search-Jobs Step 1)

> **⚠ SUPERSEDED (2026-09-23) — provider-wiring references only.** Any statement below that
> Laravel's `OurScraperProvider` points directly at the scraper API (`:9800`) on the user
> search-job path is superseded by step 7a: Laravel now uses ONE client
> (`PythonProviderServiceClient`) to the standalone Python provider service (`:9900`).
> See `docs/provider-service-integration.md`. The scraper API itself still exists and is
> reached only by Python's `own_provider` module (disabled until 7c). Historical counts below
> remain accurate for their dates.

Date: 2026-09-09. Repos locked for the frozen L0–L7 Search-Jobs implementation.
Status of each baseline captured read-only below. No implementation code changed to
produce this record; L0 is verification only.

> **RE-BASELINE (2026-09-19).** The counts below were the ORIGINAL L0 lock (2026-09-09)
> and are kept for history. Current verified counts (see "RE-BASELINE" section at the
> bottom) are: Python **144 passed**, React **28 passed / 3 files + tsc clean**, Laravel
> full suite RED (schema-collision, pre-existing), Laravel targeted scraper/search tests
> require the scraper API running on :9800. Also updated: the Python side now points at
> the DEDICATED scraper DB `psa_scraper_db` (see L3b note).

## 1. Python suite — `M:\Projects\python\psa_scraper\psascraper`
Run: `PYTHONPATH=src\psascraper python -m pytest tests -q`
Result (2026-09-09, historical): **133 passed, 0 failed** (~1.2s) — RESOLVED 2026-09-09.
Result (2026-09-19, current): **144 passed, 0 failed** (~2.2s).

RESOLUTION (owner-confirmed): the runtime switch to ``/datasets/v3/trigger`` is INTENTIONAL and
was live-tested (async path chosen). It had not been reflected in the module docstring or the
unit test. With runtime code confirmed correct, the stale docstring (module + ``submit_batch``
method) and the stale test were reconciled to ``/trigger``:
- ``src/psascraper/brightdata_client.py``: module docstring responsibilities + authoritative-
decision note + ``submit_batch`` method docstring updated from ``/scrape`` to ``/trigger``
(async submit).
- ``tests/test_brightdata_client.py::test_submit_batch_uses_scrape_and_params`` renamed to
``test_submit_batch_uses_trigger_and_params`` and URL assertion changed to
``https://api.brightdata.com/datasets/v3/trigger``.
No runtime behavior changed; this is doc/test reconciliation only. Python suite now green.

(Historical note: a prior in-progress state left 132/1 until this reconciliation; prior memory
baseline said "99 tests"; suite has grown to 133.)

## 2. Laravel feature tests — `M:\Projects\Laravel\PSA\PSA_Updated_Version\psb`
Run: `php artisan test`
Result: **53 failed, 32 passed (174 assertions)** — matches the KNOWN schema-collision RED.

Root cause (matches prior documented state): non-search feature test classes hand-build minimal
schemas inside the migrated test DB and `drop table if exists users`, which collides with the
full migrated schema (FK `credit_transactions_user_id_foreign` etc.) → SQLSTATE 3730 "Cannot
drop table 'users'". This RED is pre-existing and unrelated to Search-Jobs dedup work.

Relevant scraper tests PASS (do not regress):
- `ScraperJobDedupTest` — PASS (8 tests / 38 assertions baseline)
- `ScraperJobListTest` — PASS
Green elsewhere in the suite: Example (unit+feature), DualCreditSystemTest, TopUpFeatureTest.

## 3. React — `M:\Projects\React\people-search-vite`
### vitest: `node_modules\.bin\vitest.cmd run`
Result (2026-09-09, historical): **3 files passed (3), 28 tests passed** — GREEN.
Result (2026-09-19, current): **3 files passed (3), 28 tests passed** — GREEN.
(Note: an even earlier baseline said 19 tests / 3 files; suite now has 28 tests across 3 files.)
Files: `src/services/__tests__/database.test.ts` (8), `src/components/__tests__/AIMessageComposer.test.tsx` (6), + 1 more.

### tsc: `node_modules\.bin\tsc.cmd -b`
Result (2026-09-09, historical): **1 error** — `SearchContext.tsx(85,17)` TS2551
`error_message` missing on `ScraperJob`.
Result (2026-09-19, current): **CLEAN (exit 0)** — that error was fixed during the L6
repoint. No known tsc errors remain.

## 4. `/people/search` behavior contract (L0 gate)
To be confirmed as currently returning: local results on people-hit; `scraper_triggered` +
scraper `jobUuid` on miss. (Recorded as pending full verification at integration; not blocked now
for L1-L3.)

## Gate note
Baseline is now recorded (items above). "Baseline reproducible" = the commands above reproduce
these counts. Proceeding to L1/L2/L3 Python+DB work will NOT be expected to alter the Laravel RED
(schema-collision) or the python/React greens recorded here.

## EXECUTION ORDER (owner-confirmed 2026-09-09) — Python-phase L1b/L2/L3a/L3b

Owner re-sequenced the L0–L7 Python+DB portion into a safer, incremental order. Order changes ONLY;
the frozen architecture/SOT is unchanged (L3b final state == frozen target). No frozen layer altered,
`people` never touched, no user-visible change until L4+. Resulting execution order:

  L0 (done) → L1b → L2 → L3a → L3b → (L1a/L4/L5 Laravel) → L6 → L7

- **L1b — schema capability:** add scraper-side columns via the existing bootstrap/additive ALTER
  on the CURRENT scraper DB (`people_search_gui`): `leads.promoted_data LONGTEXT`,
  `leads.download_status` (pending|completed|failed, separate from `status`), `scraper_jobs.user_roll`.
  Do NOT touch the `people` schema / any people-related table (HARD RULE).
- **L2 — promoter boundary:** change `DataPromoter` to write its canonical relational output to
  `leads.promoted_data` instead of directly INSERTing into `people`/children; keep `status='promoted'`.
  NO data-model redesign: reuse the exact mapping/normalization/null-handling/source-position logic/
  deterministic UUIDv5 IDs. Test thoroughly against the CURRENT scraper DB (`people_search_gui`).
  L4 importer must later reproduce this deterministic DB result from `promoted_data`.
- **L3a — standalone scraper API:** build the Python API; reads scraper jobs/results + handles
  acknowledgements; test against the CURRENT scraper DB; e2e smoke:
  POST search → worker → promoted_data → GET results → acknowledgement.
- **L3b — DB isolation (Python-phase capstone):** create the dedicated EMPTY scraper DB; point
  API/worker at it; auto-bootstrap the same schema; verify from empty; re-run the same L3 smoke suite.

Confirmed deferral: `download_status` API-driven transitions are L3a/L3b, NOT L2 (L2 only provisions
the column in L1b and stops direct people writes).

## L1b + L2 + L3a DONE (2026-09-09) — live results

- **L1b (done):** `psascraper/src/psascraper/database.py` — `_ensure_brightdata_schema` now additively
  adds `leads.promoted_data LONGTEXT` + `leads.download_status VARCHAR(20)`; new
  `_ensure_scraper_jobs_user_roll()` adds `scraper_jobs.user_roll VARCHAR(20)`. Wired from
  `DatabaseManager.__init__`. Live-verified present on `people_search_gui`. People untouched.
- **L2 (done):** `promoter.py` rewritten so `DataPromoter` NEVER writes people/child tables. It
  accumulates the canonical relational payload (people + experience + education + rich tables) via
  `_new_payload()` and persists it as JSON in `leads.promoted_data` + `status='promoted'`. All
  mapping/normalization/source-position/deterministic-UUIDv5 logic preserved verbatim; `_rich_insert`
  now appends dict rows (exact old columns) instead of INSERTing. Tests updated to assert the
  `promoted_data` contract. Suite went 133→133 green (L2 covered by updated test_promoter). LIVE
  smoke: people 534→534 and experience 554→554 unchanged (no writes); company/position/experience/
  languages reproduce old DB result (the single 'education mismatch' was a date-vs-str false alarm;
  data identical).
- **L3a (done):** NEW `psascraper/src/psascraper/scraper_api.py` — dependency-free stdlib
  `http.server` HTTP service (no framework). 4 endpoints: `POST /internal/scraper-searches`,
  `GET /internal/scraper-searches/{ref}`, `GET .../{ref}/results`, `POST .../{ref}/acknowledgements`.
  Reuses existing scraper DB conventions; idempotency via `idempotencyKey`->deterministic job_uuid
  (uuid5); `user_roll` recorded only. Internal bearer token from env `SCRAPER_INTERNAL_TOKEN`;
  bind `SCRAPER_API_HOST`/`SCRAPER_API_PORT` (default 127.0.0.1:9800). ack applies `download_status`
  (Laravel never writes the leads column). New `tests/test_scraper_api.py` (9 tests, in-memory fake
  DB + real ephemeral HTTP server/route/auth). Suite now **142 passed / 0 failed**. LIVE e2e smoke
  passed: start->status(pending/completed)->results(real promoted_data)->ack(completed,
  alreadyAcknowledged, notFound); smoke artifacts cleaned from DB.

NEXT = L3b (dedicated empty scraper DB, auto-bootstrap, re-run e2e smoke from empty). Run command for
API server: `python -m psascraper.scraper_api` style via src runtime (`PYTHONPATH=src/psascraper
python src/psascraper/scraper_api.py`).

## L3b DONE (2026-09-09) — dedicated scraper DB isolated + real run succeeded

- **DB created:** `psa_scraper_db` (utf8mb4_unicode_ci), granted to `lalith@localhost` (operator-run;
  app user lacked CREATE privilege - infra prerequisite).
- **Self-host schema (`database.py::_self_host_schema`):** on an EMPTY scraper DB Python now creates the
  full `scraper_jobs` + `leads` schema (dedicated-DB form: NO cross-DB FK to Laravel `users`;
  `scraper_jobs.user_id` stays a plain nullable bigint; keeps intra-DB `leads.scraper_job_id ->
  scraper_jobs.id` FK). Runs BEFORE `_init_database` in `DatabaseManager.__init__` so a fresh DB gets the
  FULL leads schema, not the minimal one. On the SHARED DB tables exist -> no-op (safe). Idempotent.
- **Verify from empty:** `psa_scraper_db` bootstrapped 0 rows, `leads` (19 cols incl. promoted_data /
  download_status), `scraper_jobs` (20 cols incl. user_roll) - matches live schema.
- **LIVE real external run on psa_scraper_db (query "lalith jayasinghe", DISCOVER_PAGES=1):**
  started via scraper API -> Serper discovered 7 leads -> Bright Data batch submitted
  (snapshot sd_mtuf53u91faso0bucp) -> ready matched 7/7 (~57s) -> promoted 7 leads with
  `promoted_data` -> job completed progress 100. `results()` served real promoted_data for all 7
  records (genuine names/companies). JOB uuid = `a76836ee-ba70-5efa-bf2c-a9ef82a658d6`. Data left in
  psa_scraper_db for Postman validation.
- **Final state == frozen SOT:** dedicated empty scraper DB, self-bootstrapped, API+worker pointed at it,
  reproduces old relational output in promoted_data. Python-only L1b/L2/L3a/L3b complete; suite 142
  green.

NEXT after Postman validation = L1a/L4 Laravel layer (parked until operator confirms Postman).
Run the scraper API server (pointed at psa_scraper_db) for Postman:
   set DB_DATABASE=psa_scraper_db and SCRAPER_INTERNAL_TOKEN=<token>;
   python src/psascraper/scraper_api.py  (default bind 127.0.0.1:9800).

## POST-VALIDATION CHANGE (2026-09-10) - job-scoped download_status (real API semantics)

Operator design input during Postman validation: stop importing per-record (DB-replication) semantics;
the scraper is a real job/snapshot API (search -> snapshot -> download as a lot -> single ack), like
Apollo. The unit of acknowledgement is the JOB, not the lead. Applied:
- **Moved `download_status` from `leads` (per-record) to `scraper_jobs` (job-scoped).** Values:
  `not_downloaded` (default) | `downloaded`.
- **`acknowledge()` simplified (job-scoped):** `POST /internal/scraper-searches/{ref}/acknowledgements`
  needs NO body/list; marks the whole job downloaded. Idempotent. Supersedes the earlier per-record
  `sourceRecordIds` model (and the empty-list=ack-all variant).
- **Schema applied live on both `psa_scraper_db` and `people_search_gui`:** added
  `scraper_jobs.download_status` (default not_downloaded); dropped per-record `leads.download_status`.
- `status()` response now includes `downloadStatus`. `_self_host_schema` provision s scraper_jobs.
  download_status; leads CREATE no longer contains it.
- Tests updated to job-scoped ack. Python suite 144 green.
- VERIFICATION (live, single clean server on 9800, token `devkey123`): status of completed job
  `a76836ee-ba70-5efa-bf2c-a9ef82a658d6` -> downloadStatus not_downloaded; job-scoped POST ack ->
  acknowledged true / downloadStatus downloaded.
- OPS GOTCHA discovered: many orphaned scraper_api.py servers had been left binding port 9800 with
  mismatched tokens (started in separate terminals), causing intermittent 401s. Run exactly ONE
  scraper_api.py on 9800 with a known SCRAPER_INTERNAL_TOKEN. Current clean server pid 1036, token
  `devkey123`. Worker process (`-m psascraper` pid 3936) is separate and unaffected.

---

## L4–L6 DONE + L7 (retired 2026-09-19) (2026-09-10) — Laravel search-job layer + React repoint (verified live)

Executed since the L3b record above (details in `SEARCH_JOBS_IMPLEMENTATION_ORDER.md` AS-BUILT §6
and `SEARCH_JOBS_ARCHITECTURE.md` ADDENDUM):

- **L1a (Laravel DB):** migration `0001_01_01_000007_create_search_jobs_tables.php` creates
  `search_jobs`, `search_provider_attempts`, `search_job_subscribers`.
- **L4 (Laravel top layer):** `app/Services/SearchJobs/` — `SearchProviderContract`,
  `OurScraperProvider`, `SearchJobService`, `SearchJobRunner`; models `SearchJob`,
  `SearchProviderAttempt`, `SearchJobSubscriber`; `config/searchjobs.php` (base_url :9800, per-provider
  timeout, token, stale-job age).
- **L5 (wiring):** `PeopleController::search` people-miss → `SearchJobService::findOrCreate()` →
  returns `searchJobUuid` (+ `jobUuid` alias for cutover). `GET /api/search-jobs` (list) and
  `GET /api/search-jobs/{uuid}` (show) — owner/subscriber scoped. `LeadSearchController` route
  `POST /leads/search` is COMMENTED OUT (retired); the class file still exists.
- **L4 runtime fix (real-time):** `SearchJobController::show()` calls
  `SearchJobRunner::finalizeIfReady()` before responding, so each ~3s React poll advances progress
  and finalizes on first observed `completed` — see ARCHITECTURE ADDENDUM. Scheduler
  (`search-jobs:run`, `everyMinute()`) is a BACKSTOP only.
- **L6 (React):** `searchPeople` returns `searchJobUuid`; `SearchContext`, `SearchHistoryManager`,
  `database.ts` (`getSearchJobs()`), `types/index.ts` poll `/api/search-jobs/*` only. `SearchJobs.tsx`
  remains un-routed/dead. **tsc clean; vitest 28 pass.**
- **L7 (RETIRED 2026-09-19):** legacy `ScraperJobController` (`GET /scraper-jobs`,
  `/scraper-jobs/{id}`) read `scraper_jobs`/`leads` DIRECTLY from the Laravel DB (`ScraperJob::query()`,
  `DB::table('leads')`) — a broken direct-DB coupling after the 2026-09-19 `.env` change (Python writes
  `psa_scraper_db`, not `people_search_gui`). Verified no rendered UI / live caller used them (React
  Search History was repointed off them on 2026-09-10; `SearchJobs.tsx` was un-routed). **Removed
  2026-09-19:** both routes commented out in `routes/api.php`; React `SearchJobs.tsx` deleted;
  `getScraperJobs()`/`getScraperJobStatus()` removed from `database.ts`; `formatRelative` moved to
  `src/utils/format.ts`. Class + `ScraperJob`/`Lead`/`ScraperJobSubscriber` models kept on disk for
  reference. Verified: `tsc` clean, vitest 28 PASS, `route:list` no longer exposes `/scraper-jobs`.

## OPEN GAPS (as of 2026-09-19)

1. **`user_roll` admin/role notion NOT implemented.** `OurScraperProvider` sends a hardcoded
   `'user_roll' => 'user'`. The frozen design says Laravel must derive it from a real admin/role
   concept on `users` (no `role`/`admin` column exists today). Open build item.
2. **Legacy scraper-job endpoints** — RETIRED 2026-09-19 (routes commented out; React dead code
   removed). Direct-DB coupling now dormant; class/models remain for reference only.
3. **`ScraperJobDedupTest`** (Laravel) is pre-L5: it calls `/people/search`, which now routes a
   people-miss through `SearchJobService` → HTTP `127.0.0.1:9800`. With the scraper API DOWN the 8
   tests fail with `cURL error 7` (not a code regression). They pass when the scraper API is up, or
   must be rewritten to mock the provider path.

## RE-BASELINE (2026-09-19) — current verified counts

| Component | Command | Result |
|-----------|---------|--------|
| Python | `PYTHONPATH=src\psascraper python -m pytest tests -q` | **144 passed** |
| React vitest | `node node_modules\vitest\vitest.mjs run` | **28 passed / 3 files** |
| React tsc | `node node_modules\typescript\bin\tsc -b` | **clean (exit 0)** |
| Laravel full feature suite | `php artisan test` | **RED** — known schema-collision (`SQLSTATE 3730 Cannot drop table 'users'`); pre-existing, unrelated |
| Laravel dedup/realtime/provider | `php artisan test --filter=...` | needs scraper API on :9800 for the `/people/search` path; otherwise `cURL error 7` |

Note: the services (scraper API :9800, Laravel :8000, React :5173) are NOT running by default; the
stack is started on demand via the `.bat` launchers (see psascraper `docs/STACK_RUNBOOK.md`).

# Dissemify — Search-Jobs Architecture & Implementation Plan (Step 1)

> **⚠ SUPERSEDED (2026-09-23) — provider-wiring sections.** §1 (northbound flow), §3(a)/(c) and the
> "two hard boundaries" text describe Laravel's `OurScraperProvider` talking DIRECTLY to the scraper
> API on the user search-job path. As of step 7a that is SUPERSEDED: Laravel now has a SINGLE client
> (`PythonProviderServiceClient`) to the **standalone Python provider service** (psa_api_layer), which
> owns provider order/fallback + all vendor I/O. See **`docs/provider-service-integration.md`**
> (authoritative for 7a). The rest of this document (data ownership §2, schema §4, reliability §6,
> rollout §7) remains valid history. Do NOT wire a Laravel-side provider chain/manager/order map.
>
> **⚠ AMENDED (2026-09-24) — dedup scope.** The §4 "Dedup note" below stated that
> `UNIQUE(active_fingerprint)` "permits repeat terminal searches". The DB column is UNCHANGED — but a
> NEW, PERMANENT, ALL-STATUS dedup on `fingerprint` is added (see §4a). Both layers now coexist:
> `active_fingerprint` = concurrent/in-flight dedup; `fingerprint` = permanent dedup covering every
> status. Owner rule (verbatim, 2026-09-24): **"dedup them regardless the status of the record —
> running, completed, failed, empty — do not care. Dedup completely, ever. Never re-run a matching
> query again."** Authority for the implementation: `implementation_plan` / next-task marker in
> `docs/SEARCH_JOBS_IMPLEMENTATION_ORDER.md` (Post-L7).
>
> **FROZEN / APPROVED (2026-09-09) — signed by S/E Lalith Jayasinghe.**
> **IMPLEMENTED (status 2026-09-19): Laravel L1a/L4/L5 + React L6 are built and live-verified
> end-to-end (owner-confirmed). Python L0–L3 were built + Postman-validated 2026-09-09/10. L7
> (legacy endpoint retirement) is DONE — the legacy `/scraper-jobs` endpoints were retired
> 2026-09-19 (routes commented out; React dead code removed). See
> `docs/SEARCH_JOBS_IMPLEMENTATION_ORDER.md` §7 and `docs/L0_BASELINE_RECORD.md` OPEN GAPS for the
> as-built state. Design alterations since the freeze are in the ADDENDUM below.**
> Authoritative design for Step 1. Implementation sequencing lives in
> `docs/SEARCH_JOBS_IMPLEMENTATION_ORDER.md`. Contract record (addenda noted A → approved) in
> `workspace/search-jobs-contract-notes.md`.
>
Authoritative forward-looking design for the multi-provider advanced-search redesign.
Author: engineering analysis (2026-09-09). Status: **FROZEN / APPROVED and (L1a/L4/L5/L6) IMPLEMENTED**
(L7 retired 2026-09-19), Read alongside the frozen `agent.md` (implemented baseline) and `todo.txt` (overview).
This doc describes the architecture and the concrete steps taken to reach it without breaking the
frozen local-search / scraper behaviour.

> Corrections confirmed by the product owner on 2026-09-09:
> 1. `search_jobs → scraper_jobs` is NOT a direct hop. `OurScraperProvider` never writes
>    `scraper_jobs`; it calls the standalone Scraper API (HTTP), which owns `scraper_jobs`
>    on the dedicated scraper DB.
> 2. Scraper-job completion is NOT the end of the flow. Completion → `promoted_data` →
>    Laravel import/copy into people → acknowledgement → `search_job` completes.

---

## ADDENDUM (2026-09-10) — real-time poll-driven finalize (targeted runtime fix, owner-approved)

This section RECORDS a targeted runtime bug-fix applied to the implemented L4/L5 layer
(it does NOT reopen the frozen design). It supersedes the earlier assumption that the
Laravel **minute reconciler** is the source of UI progress and the trigger for completion.
It does not change data ownership, the people HARD RULE, the promoted_data handoff, the
HTTP/no-direct-DB boundary, or the scraper API contract — it only changes HOW LARAVEL
advances progress and WHEN it performs the completion import relative to the browser poll.

Context (the bug): progress/finalization were driven solely by `search-jobs:run`
(`Schedule::command(...)->everyMinute()`), so the value React polled (`search_jobs.progress`)
updated ~once per minute and completion waited up to a minute after the scraper actually
finished. Laravel 12 `schedule:work` / cron only fire the scheduler once per minute, so a
sub-minute (e.g. `everyTenSeconds`) scheduler would NOT fire faster — it was not a viable fix.

Fix (verified live, 2026-09-10):
1. `SearchJobController::show()` — the endpoint React polls every ~3s — now calls
   `SearchJobRunner::finalizeIfReady($uuid)` before returning. That:
   • re-syncs native provider progress into `search_jobs.progress` live on each poll
     (fresh ~3s updates instead of 60s);
   • the FIRST poll that observes native `completed` performs download → import into
     `people` → ack → marks `succeeded` IN THAT SAME RESPONSE. Final-result latency drops
     from ~60s to the poll cadence (~3s).
   • wrapped in try/catch — a brief scraper-API blip falls back to the reconciled row
     (no 500) and a later poll/tick retries.
2. `SearchJobRunner` — added `finalizeIfReady()`, shared by the poll path and the
   reconiler; completion import is now **overlap-safe**: wrapped in `DB::transaction` +
   `lockForUpdate` on the job row so a racing poll + reconciler both observing
   `completed` import exactly ONCE (importer is additionally idempotent).
3. Scheduler stays `everyMinute()` as a **backstop** only — it reaches terminal for jobs
   NO browser is polling (e.g. tab closed); the always-on ~3s poll is the real-time driver.

Verified live (2026-09-10, real scraper data in `psa_scraper_db`): a `search_job` pointing
at a real completed scraper job finalised to `succeeded` and imported person `wasim-akram-cs`
(exp/edu/certs/projects children) into `people` on the first poll — no minute wait.
Regression-tested: `SearchJobRealtimePollTest` (2 tests/10 assertions PASS) + existing
`OurScraperProviderTest` (4 tests PASS). Code touchpoints: `SearchJobController::show()`,
`app/Services/SearchJobs/SearchJobRunner.php`, `tests/Feature/SearchJobRealtimePollTest.php`.

---

## ADDENDUM 2 (2026-09-19) — as-built status vs this design

This design is **implemented** for the Laravel + React layers. Concise as-built map:

| Layer | Status | Where |
|-------|--------|-------|
| Python L1b/L2/L3a/L3b | DONE (2026-09-09/10) | `psascraper` src + `docs/L0_BASELINE_RECORD.md` |
| Laravel L1a (tables) | DONE | `database/migrations/0001_01_01_000007_create_search_jobs_tables.php` |
| Laravel L4 (top layer) | DONE | `app/Services/SearchJobs/*`, `app/Models/SearchJob*`, `config/searchjobs.php` |
| Laravel L5 (wiring) | DONE | `PeopleController::search` → `SearchJobService`; `GET /api/search-jobs[/{uuid}]`; `LeadSearchController` route retired |
| React L6 (repoint) | DONE | `SearchContext`, `SearchHistoryManager`, `database.ts`, `types`; tsc clean, vitest 28 |
| L7 (retire legacy) | RETIRED 2026-09-19 | routes commented out; React dead code removed (class/models kept for reference) |

Live end-to-end verified by the operator (search → scraper API → worker → promoted_data →
Laravel import → ack → terminal) and re-confirmed 2026-09-19.

Open gaps (details in `L0_BASELINE_RECORD.md` OPEN GAPS):
1. `user_roll` is sent hardcoded as `'user'` by `OurScraperProvider`; the design's "real admin/role
   concept on `users`" is NOT implemented (no role/admin column exists).
2. ~~Legacy `/scraper-jobs` endpoints directly read the Laravel DB's scraper tables~~ — RETIRED
   2026-09-19 (routes commented out; React dead code removed).
3. `ScraperJobDedupTest` is pre-L5 and requires the scraper API on :9800 (else `cURL error 7`).

Datastore (2026-09-19): `psascraper/.env` `DB_DATABASE=psa_scraper_db` (dedicated). Laravel stays on
`people_search_gui`. HTTP-only bridge on :9800.


---

## 1. Northbound flow (authoritative, corrected)

```text
React  [POST /people/search]
  ↓
Laravel PeopleController::search
  ↓  (validate + quota gates unchanged)
  local people search          [Laravel DB: people]
  ├─ people hit  → return people results
  └─ people miss → SearchJobService
        ↓
  search_jobs.create/reuse     [Laravel DB]  (active-fingerprint dedup, owner/subscribers)
        ↓
  SearchProviderManager
        ↓
  OurScraperProvider           (unified provider contract)
        ↓  HTTP  (internal token, Apache2 reverse proxy)
  Scraper API Service   [DEDICATED scraper DB]
        ↓
  scraper_jobs  →  Python worker  →  Serper/Bright Data  →  leads.enriched
        ↓                           (worker keeps ALL normalization logic)
  leads.promoted_data + leads.status='promoted'
        ↓  HTTP  GET results
  Laravel Search Job Worker: structured copy/upsert promoted_data → people (+ children)
        ↓  HTTP  POST acknowledgements (Laravel signals outcome; API sets leads.download_status)
  search_job completes (succeeded | no_results | failed)
        ↓
  React polls /api/search-jobs/{searchJobUuid} → refresh local people search on success
  (NOTE 2026-09-10: this poll is now the real-time driver — see ADDENDUM above. It
   finalizes completion, and on success React re-runs the local people search once.)
```

**Two hard boundaries (do not violate):**
- **Database split:** Laravel DB owns `people`, `search_jobs`, `search_provider_attempts`,
  subscribers, user state/results. Dedicated scraper DB owns `scraper_jobs`, `leads`, execution/
  enrichment state, `promoted_data`, download/ack tracking. **No cross-DB FK, no direct access.**
  Scraper DB begins **empty**; no migration/backfill of old scraper data.
- **API-only:** Laravel's top-level layer never reads/writes scraper tables/models. Only
  `OurScraperProvider` talks to the scraper service, over HTTP.

---

## 2. Data ownership & outcome rules

- `people` = only user-searchable source. `people`-hit resolves; a LinkedIn identity already in
  `people` → local search resolves it → NO user-triggered advanced search.
- `leads` = private staging/enrichment; never a user result; never a decision gate.
- Only a genuine new-identity `people` miss creates a `search_job`.
- Later refinement/re-enrichment of existing people = separate backend script (outside this path).

Outcome mapping (Laravel only READS native scraper state; no Laravel scraper retry/timeout):
- scraper API `failed`/permanently failed → attempt/search-job `failed`
- scraper API `completed` but no usable `promoted_data` → `no_results`
- `promoted_data` copied into `people` (≥1) → `succeeded`

**HARD RULE (owner, 2026-09-09): MUST NOT change `people` and its related tables in any way**
(no DDL, no semantic change). Related = education, experience, social_profiles, languages,
certifications, projects, publications, volunteer_experience, honors_and_awards, recommendations.
- Laravel importer writes ONLY to EXISTING people-domain columns (like promoter.py today).
- `promoted_data` carries canonical promoter output mapped to EXISTING columns only.
- Laravel copy code MUST ignore/tolerate unknown promoted_data fields so future promoter
  additions never force a people-schema change.
- If any implementation step would require ALTERING the people domain, that is a GATE to raise
  BEFORE proceeding.

---

## 3. Components REQUIRED (map to code)

### (a) Scraper API Service — NEW standalone Python HTTP service (keep SIMPLE, no heavy framework)
- Servers 4 endpoints (see §5). Owns the dedicated scraper DB + Python worker lifecycle.
- Relationship: independent **Scraper API process** (lightweight HTTP) + independent **Python
  Worker process** (existing long-running `run_forever()` loop). Both share the dedicated scraper
  DB. Worker keeps running if the API restarts.
- Apache2 reverse-proxies the internal Scraper API (baseline; not LiteSpeed/Nginx).
- Both processes independently supervised/restarted.

### (b) Python worker changes — the ONLY scraper-side change
- **Current `people` writers (must re-target, not relocate logic):**
  - `psascraper/src/psascraper/promoter.py` — `DataPromoter.promote_job_results`/`_process_single_lead`
    (INSERT INTO people, experience, education, rich children; UPDATE leads → 'promoted').
  - `psascraper/src/psascraper/dbrecovery.py` — `recover_completed_leads_to_people()` (second people writer).
- `dbrecovery.py` is **admin/backend-only** going forward; excluded from the user/API path and from
  the user search-job flow. May write people only when used by the future admin scraper.
- The worker KEEPS: Serper discovery, Bright Data enrichment, native progress, scraper-job
  lifecycle, retry/failure, `leads.status='promoted'`, and ALL normalization/promotion mapping.
- It must STOP writing `people`/child tables in the user path, and instead write its final
  structured output (the exact rows it would have inserted) into NEW column **`leads.promoted_data`**
  (JSON). `leads.normalized_data` already exists for a different purpose — do NOT use/rename it.

### (c) Laravel changes — structured copier + top-level search layer
- **Remove:** the leads-cache branch in `PeopleController::performAdvancedLeadSearch()` (leads no
  longer a result source or a decision gate); controller no longer returns a scraper UUID (returns
  `searchJobUuid`); controller never creates `scraper_jobs`.
- **Retire `LeadSearchController`** (`POST /leads/search`): second live leads-returner +
  scraper_jobs creator with NO React caller and NO credit spend. RESOLVED: it is NOT the
  credits-spending local search (that's PeopleController, kept intact) — it is dead legacy and
  approved removed/deprecated. Verified safe (no tests/React/credits coupling).
- **Add top-level search layer:** `search_jobs`, `search_provider_attempts`, `search_job_subscribers`
  tables + models + `SearchJobService` (create/reuse/canonicalize/dedup/owner-subscriber) +
  `SearchProviderManager` + `SearchProvider` contract + `OurScraperProvider` + `SearchJobRunner`
  (worker/runner/reconciler).
- **Add import/copy service:** pure structured copier of `promoted_data` → `people`/children.
  Never reimplements source-position/company-title/deterministic-id/rich-field logic.
- **Add endpoint:** `GET /api/search-jobs/{searchJobUuid}` (owner/subscriber). The ONLY React
  job-status contract.
- **users.role/admin:** current `users` has NO role/admin column (verified). Laravel must first
  gain an admin/requester-type notion so it can derive `user_roll`.

### (d) React changes
- `searchPeople` → returns `{ ... , searchJobUuid }` (people-miss). Poll `search-jobs/{uuid}` only.
- Remove scraper UUID/endpoint coupling from `SearchContext`, `SearchHistoryManager`, `SearchJobs`,
  `database.ts` (getScraperJobStatus/getScraperJobs), converters, types.
- On terminal `succeeded` → refresh local people search once; `no_results`/`failed` → message, no
  fabricated results.

---

## 4. Schema (Laravel DB — new tables)

### `search_jobs`
- id BIGINT PK, uuid CHAR(36) (public), user_id FK(users, owner),
- name/title/company/location (canonical), fingerprint VARCHAR(64), active_fingerprint VARCHAR(64) NULL,
- status VARCHAR(20) (pending/running/succeeded/no_results/failed/timed_out/cancelled/superseded),
- progress SMALLINT, current_provider, current_attempt_id, current_message, result_count INT,
- search_type default 'people', search_params JSON, error_summary, started_at/completed_at, timestamps.
- `UNIQUE(active_fingerprint)` (active = fingerprint, terminal = NULL → DB-enforced active dedup).
- Dedup note: `UNIQUE(active_fingerprint)` permits repeat terminal searches (NULL) while blocking two
  active equivalent searches. **not** UNIQUE(fingerprint,status).
- AMENDED (2026-09-24): a SECOND dedup layer — PERMANENT and ALL-STATUS — is enforced on `fingerprint`
  (see §4a). The DB UNIQUE above is unchanged; the new layer is enforced in `SearchJobService`
  (a read before job creation), so a matching job of ANY status is REUSED instead of re-run.
  Owner rule (verbatim): "dedup them regardless the status of the record — running, completed, failed,
  empty — do not care. Dedup completely, ever. Never re-run a matching query again."

### §4a — Permanent, all-status query dedup (ADDED 2026-09-24)

**Rule (owner, verbatim):** *"dedup them regardless the status of the record — running, completed,
 failed, empty — do not care. Dedup completely, ever. Never re-run a matching query again."*

- **Layer 1 (existing, unchanged):** `UNIQUE(active_fingerprint)` — concurrent/in-flight dedup. Two
  simultaneous equivalent searches collapse to one job; `finish()` releases the slot (NULL) on terminal.
- **Layer 2 (NEW):** a PERMANENT dedup keyed on `fingerprint` (the canonical criteria hash, already
  stored and never cleared). A read **before job creation** in `SearchJobService` reuses an existing
  matching job **for ANY status** — there is no status filter and no TTL.
- **Effect:** once a criteria set has been searched, no matching search ever creates a new job or
  re-runs the provider chain — for any user, forever, regardless of the prior job's outcome.
- **Scope of enforcement:** `SearchJobService::createOrReuse()` (read), i.e. the HTTP call to the
  provider service is never made for a matching criteria set. The Python service is untouched
  (it has no criteria memory; Laravel is the only gate).
- **Not changed:** job-level semantics are unchanged — a job still reaches `no_results`/`succeeded`/
  `failed` and is still terminal (never re-claimed). This adds a *query*-level memory on top.
- **Open implementation detail (owner decision, not yet made):** whether a deduped match consumes a
  user credit and how Search History renders a reused past job. Record before implementing.

### `search_provider_attempts`
- id PK, search_job_id FK(ON DELETE CASCADE), provider VARCHAR(50), sequence SMALLINT,
- status (queued/running/succeeded/no_results/failed/timed_out/cancelled/superseded),
- outcome VARCHAR(20), provider_reference VARCHAR(72) (opaque scraper job uuid),
- progress SMALLINT, usable_results_count, idempotency_key VARCHAR(72),
- started_at/completed_at/last_synced_at, error_code/error_message, metadata JSON, timestamps.
- `UNIQUE(idempotency_key)` + `UNIQUE(provider_reference)`.

### `search_job_subscribers`
- id PK, search_job_id FK(CASCADE), user_id FK(CASCADE), created_at. `UNIQUE(search_job_id,user_id)`.
- (Search-job level; NOT ScraperJobSubscriber.)

### Dedicated scraper DB (new, begins empty)
- scraper-owned: `scraper_jobs`, `leads` (+ NEW `promoted_data LONGTEXT`), `scraper_jobs.download_status`
  (`not_downloaded`|`downloaded`, JOB-scoped — moved off `leads` on 2026-09-10), delivery/ack ledger,
  Bright Data snapshot/batch state.
- No `people`; drop `scraper_jobs.user_id`-style cross-DB FK (scalar requester key only if needed).
- `user_roll` col on scraper_jobs (sole purpose: select scraper pipeline path — NOT dedup, NOT authz).
- **Runtime (2026-09-19):** the live DB is `psa_scraper_db`, selected via `psascraper/.env`
  `DB_DATABASE`. Laravel keeps `people_search_gui`; bridge = scraper API over HTTP only.

---

## 5. Scraper API contract (internal HTTP; token auth)

- `POST /internal/scraper-searches`
  req `{ criteria:{name?,title?,company?,location?}, idempotencyKey, user_roll }`
  res `{ providerReference, state:"queued|running" }`
- `GET /internal/scraper-searches/{providerReference}`
  res `{ reference, state:"pending|processing|completed|failed", progress, records…,
        startedAt, completedAt, error }`  (native progress faithful; no fabricated stage/batch/page)
- `GET /internal/scraper-searches/{providerReference}/results`
  res ONE job-level array after job completes: `{ jobUuid, status:"completed",
        records:[ { promoted_data }, … ] }`
- `POST /internal/scraper-searches/{providerReference}/acknowledgements`
  req: NO body (JOB-scoped ack; superseded the earlier per-record `sourceRecordIds` model on
  2026-09-10). Marks the whole job downloaded. idempotent.
  res `{ acknowledged, alreadyAcknowledged, notFound }`
  Effect: API sets `scraper_jobs.download_status` (`not_downloaded`→`downloaded`); does NOT alter
  `leads.status`. (Laravel never writes the scraper-DB column; it signals outcome via ack.)

Progress/status rules:
- Laravel maps native terminal states only; introduces NO scraper retry/timeout.
- Scraping retries + max timeout are SCRAPER-LEVEL (as already done). Laravel polls snapshot
  status and reacts to the terminal the scraper API emits (completed/failed/permenantly_failed).
- For safety, each individual provider (OurScraperProvider included) carries ITS OWN
  provider-level timeout guard — a safety trip only, not a Laravel scraper retry.
- `search_job.progress = active provider-attempt progress` (one provider). No artificial aggregates.
- Worker continues computing native `scraper_jobs.progress`; API exposes it verbatim.

---

## 6. Reliability handling

- A. Laravel copies a person then crashes before ack → idempotent re-import (people.id/child ids)
       + re-ack. No duplicate.
- B. Duplicate result delivery → idempotent upsert; no dup children (deterministic ids).
- C. Duplicate acknowledgement → scraper ack idempotent; leads.status untouched.
- D. Partial Laravel copy failure → ack only committed subset; rest retried (copy phase).
- E. Scraper API permanently failed → Laravel maps attempt/search-job 'failed' (no Laravel retry).
- F. Scraper completed, no promoted records → 'no_results'.
- G. Stale scraper-job / top-level job → scraper-side staleness = worker-owned; top-level fencing to
     terminal (configurable age). Distinguish from scraper retries (scraper-side).
- H. Active search-job dedup → DB UNIQUE(active_fingerprint) + insert-else-subscribe; terminal release.
- I. Provider-attempt idempotency → UNIQUE(idempotency_key) + UNIQUE(provider_reference).

---

## 7. Migration / rollout discipline

- Laravel `database/migrations/` = the 6 migrated files; server-side `database/migrations/` is EMPTY
  (schema lives in live DB). **Never run `php artisan migrate` blindly on the server.**
- Apply each new Laravel table as a single, operator-reviewed migration to local (Laragon
  `people_search_gui`) + production in lockstep. One migration at a time.
- Scraper DB is NEW: provision via the scraper service/worker bootstrap (self-`CREATE TABLE IF NOT
  EXISTS` pattern already in `database.py` `_init_database`/`_ensure_brightdata_schema`); add
  `promoted_data`/`download_status`/`user_roll` columns there.

---

## 8. Test coverage required (summary)

- People-only search (local hit → results + SearchHistory; no search_job).
- Leads never user-visible (people-miss that only matches leads → search_job, no lead rows in response).
- Existing-identity rule: identity in people → resolves, no user-triggered advanced search.
- search_job create/reuse + concurrent active dedup (DB UNIQUE).
- Ownership/subscriber authorization (owner+subscriber read; 403 otherwise; no cross-user leak).
- Provider attempt idempotency (UNIQUE keys; one POST per attempt).
- promoted_data creation (JSON person+children, deterministic ids, status→promoted), no Python people-write.
- Scraper API start/status/results/ack (HTTP only; internal token).
- Dedicated empty scraper DB (self-provision; no cross-DB; no backfill).
- Laravel structured copy/upsert of promoted_data; duplicate-delivery/ack safety; crash-then-retry.
- Outcome mapping succeeded/no_results/failed; native progress projection; no synthetic stage.
- React polls search-jobs only; refresh local people on success; no fabricated results on no_results/failed.
- Unchanged Serper/Bright Data/worker enrichment + claim/lock behaviour.

---

## 9. Open implementation parameters (not design conflicts)

Most prior open parameters were RESOLVED by owner answers (2026-09-09) — see the
contract note. What remains are concrete build values, not design decisions:
1. **Admin/`user_roll` source mechanism** — RESOLVED to do it properly: add a real
   admin/role concept on the Laravel users side so `user_roll` is derived from authed account.
   Open build detail only: exact representation (e.g. `users.role` col value set vs other).
2. **`promoted_data` container** — RESOLVED (authoritative): REUSE the existing promoter’s
   canonical output/mapping logic as the source of truth. Do NOT invent a new semantic schema or
   duplicate transformation rules. Store that output in `leads.promoted_data` in whatever
   serialization is required for transport/storage (format is transport detail only). Output
   already targets EXISTING people-domain columns (HARD RULE: never change people/related tables).
3. **Timeout/retry ownership** — RESOLVED: scraper-level retries + max-timeout; Laravel reacts
   to scraper terminal state; PLUS an individual-provider (OurScraperProvider) safety timeout.
4. **Scraper API host** — RESOLVED: co-located on the same host now; upgradeable to separate
   host later. Apache2 reverse-proxy baseline.
5. **LeadSearchController** — RESOLVED: approved removed/deprecated (not the credit-spending
   path).
6. **Python scraper API framework** — RESOLVED: keep it simple; no heavy framework.

Truly remaining build values only (no decision): concrete Apache2 path/port, internal-token
value, provider-timeout duration, admin-role representation. These are picked at build time.

---

## Related
- Disciplined contract record (workspace): `search-jobs-contract-notes.md`.
- Implemented baseline (authoritative, frozen): `agent.md`.
- Overview of the original ask: `todo.txt`.

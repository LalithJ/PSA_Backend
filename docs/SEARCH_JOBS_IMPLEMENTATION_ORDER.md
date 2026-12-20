# Search-Jobs Implementation Order (Step 1)

> **FROZEN / APPROVED (2026-09-09) — signed by S/E Lalith Jayasinghe.**
> **REFROZEN (2026-09-10): the standalone scraper API is WORKING and TESTED (Python L0–L3 executed +
> operator Postman validation). Design alterations made during that build are recorded in the
> "As-built" section below.**
> **STATUS UPDATE (2026-09-19): Laravel L1a/L4/L5 and React L6 are now IMPLEMENTED and were
> live-verified end-to-end (owner-confirmed). L7 is DONE — the legacy `/scraper-jobs` endpoints
> were retired 2026-09-19 (routes commented out; React dead code removed); see the As-built section
> and `L0_BASELINE_RECORD.md` OPEN GAPS.**
> This implementation order (L0–L7) is owner-approved as the plan to execute. Treat it as
> authoritative for sequencing alongside `docs/SEARCH_JOBS_ARCHITECTURE.md` and
> `workspace/search-jobs-contract-notes.md`.

> **NEXT IMPLEMENTATION TASK (2026-09-24) — Permanent, all-status query dedup (Post-L7).**
> Owner-authorized, ordered as the NEXT implementation task (before the provider-service follow-ups).
> **Rule (owner, verbatim):** \"dedup them regardless the status of the record — running, completed,
> failed, empty — do not care. Dedup completely, ever. Never re-run a matching query again.\"
> **Deliverable:** in `SearchJobService::createOrReuse()`, add a permanent dedup read keyed on
> `fingerprint` (ANY status) so a matching criteria set reuses the existing job and never re-runs the
> provider chain. Keep `UNIQUE(active_fingerprint)` unchanged. Requires an INDEX on `fingerprint`.
> **Layer:** Post-L7 (L0–L7 all DONE/RETIRED). **Sequence:** before the provider-service follow-ups
> (queue-driven monitoring, own_provider rich-field backfill).
> **Design record:** `SEARCH_JOBS_ARCHITECTURE.md` §4a + banner. **Docs conflict resolved by:**
> the 2026-09-24 banner in `SEARCH_JOBS_ARCHITECTURE.md`.
> **Open decision before coding:** credit-charge behaviour + Search History rendering for a reused match.
> **Regression test to add (fail-before):** second identical `findOrCreate()` for a query whose prior job
> is terminal must NOT create a new job and must NOT call the provider client.
>
> Disciplined, dependency-ordered implementation plan for turning the current scraper path into a
> standalone multi-provider acquisition service. Each layer builds on a stable prior layer; nothing
> below must surface change to users until the full stack is up. Layers are listed in execution
> order. Cross-references: `docs/SEARCH_JOBS_ARCHITECTURE.md` (design), frozen `agent.md` (baseline),
> `workspace/search-jobs-contract-notes.md` (authoritative contract).

HARD INVARIANTS (do not violate, regardless of layer):
- Never change `people` or its related tables (DDL or semantic). Importer writes existing columns only.
- Never break the working credits/local-search system (`PeopleController::search` + SearchHistory spend).
- No Laravel→scraper-DB access; scraper API is HTTP-only; scraper DB starts empty; no backfill.
- Scraper job creation never happens from a controller; it lives behind the scraper-service API.

---

## LAYER 0 — Baseline lock (verify, do not change behaviour)
- Record current pass counts: Laravel feature tests (esp. ScraperJobDedup 8, ScraperJobList 4),
  python suite, React vitest + tsc. Document the known schema-collision-red full-suite.
  (Actual locked counts — see `L0_BASELINE_RECORD.md`: Python 133→**144**, React **28** tests + tsc
  clean, Laravel full-suite RED. Original plan text said "python suite (99)" — stale.)
- Confirm current `/people/search` returns: local results on people-hit; `scraper_triggered`
  + scraper `jobUuid` on miss. This is the contract we will change ONLY at the React flap layer.
- Gate: baseline reproducible.

## LAYER 1 — DATABASE CHANGES (do first; pure additions, nothing routed to them yet)

### 1a. Laravel DB — new top-level tables (one migration at a time on local + prod in lockstep)
New migration(s) creating ONLY:
- `search_jobs`
  - uuid CHAR(36) NOT NULL (public), user_id BIGINT UNSIGNED FK(users),
  - name/title/company/location, fingerprint VARCHAR(64),
  - active_fingerprint VARCHAR(64) NULL, `UNIQUE(active_fingerprint)`,
  - status VARCHAR(20) (pending/running/succeeded/no_results/failed/timed_out/cancelled/superseded),
  - progress SMALLINT, current_provider, current_attempt_id, current_message, result_count INT,
  - search_type DEFAULT 'people', search_params JSON, error_summary,
  - started_at/completed_at + timestamps. Owner = user_id.
- `search_provider_attempts`
  - search_job_id FK(CASCADE), provider, sequence, status, outcome, provider_reference,
    progress, usable_results_count, idempotency_key,
    `UNIQUE(idempency_key)`, `UNIQUE(provider_reference)`, started/completed/last_synced,
    error_code/error_message, metadata.
- `search_job_subscribers` `UNIQUE(search_job_id, user_id)`.

### 1b. Scraper-side DB/columns (provisioned by scraper bootstrap on the new empty scraper DB)
- On `leads`: add `promoted_data LONGTEXT` (NEW; keep `normalized_data` untouched) and
  `download_status VARCHAR(20)` (pending/completed/failed) separate from `status`.
  NOTE (2026-09-10, superseded): `download_status` was later moved JOB-scoped onto `scraper_jobs`
  (`not_downloaded`|`downloaded`); the per-record `leads.download_status` was DROPPED. See §5 as-built.
- On `scraper_jobs`: add `user_roll VARCHAR(20)` (user|admin), set by Laravel start request;
  immutable; sole purpose = select scraper pipeline path. Remove none of the existing columns.
- Provision via the existing `DatabaseManager`/scraper bootstrap `CREATE TABLE IF NOT EXISTS` +
  additive `ALTER` path (already the pattern in `_ensure_brightdata_schema`). No migration/backfill
  of existing data (empty scraper DB).
- Gate: tables exist in both DBs, are empty, roll back cleanly (Laravel side), and nothing routes
  to them yet.

## LAYER 2 — SCRAPER-SIDE (Python) first serverless change: re-target promoter output
- Worker KEEPS all mapping/normalization/progress/status.
- Change `DataPromoter` to STOP writing `people`/child tables; instead serialize its canonical
  per-lead output to `leads.promoted_data` (JSON transport of the exact rows it would have
  inserted) and keep `leads.status='promoted'`. `normalized_data` untouched.
- Add `download_status` handling (job-scoped `not_downloaded`→`downloaded`) driven by scraper API, not Laravel.
- Update python tests (promoter/async-cycle/full-lifecycle/worker). `dbrecovery.py` left in repo,
  admin-only, excluded from user path.
- Gate: python suite green; no people writes from the worker; a live isolated run produces
  `promoted_data` + `status='promoted'`.

## LAYER 3 — SCRAPER-SIDE standalone Python API service (new process)
- Add a lightweight HTTP server (no heavy framework) exposing the 4 endpoints:
  `POST /internal/scraper-searches`, `GET /.../{ref}`, `GET /.../{ref}/results`,
  `POST /.../{ref}/acknowledgements`.
- It owns the dedicated scraper DB and reuses current scraper internals (create/read scraper
  job, produce native progress, expose promoted_data, apply download_status from acks, idempotent
  acks).
- Same host now; Apache2 reverse-proxies it. Internal token auth.
- Independent from the worker process (worker keeps running if API restarts); both share the
  scraper DB.
- Gate: endpoints return start/status/results/ack correctly against a test job; curl-smoke.

## LAYER 4 — LARAVEL top-level search layer (build behind DISABLED flag; nothing user-visible)
- Models: `SearchJob`, `SearchProviderAttempt`, `SearchJobSubscriber` (+ relations).
- `SearchProvider` contract + `SearchProviderManager`; `OurScraperProvider` (HTTP client to the
  scraper API; maps start/status/results/ack; per-provider safety timeout).
- `SearchJobService`: canonicalize criteria, active-fingerprint create/reuse, owner/subscriber.
- Copy/import service: pure structured copy of `promoted_data` → existing people columns
  (idempotent, deterministic child ids from existing promoter output; ignore unknown fields).
  + Laravel Http client to the scraper API.
- Search Job Worker/Runner (queue or DB-poll) + reconciler: start attempt, poll scraper API,
  import, ack, finalize. Gate: all behind a flag; behaviour unchanged; unit tests green.

## LAYER 5 — LARAVEL wiring: PeopleController → search-job flow (flag ON)
- `PeopleController::search` people-miss → `SearchJobService` → returns search-job UUID; with the
  leads-cache branch removed; no scraper UUID returned anywhere.
- Remove leads read-to-result (leads never user-visible / decision gate).
- Add `Get /api/search-jobs/{uuid}` (owner/subscriber). Retire/deprecate `LeadSearchController`
  route/class (verified dead, non-credit).
- Outcome mapping wired (scraper terminal → succeeded/ng_results/failed).
- Register Search Job Worker scheduling. Gate: E2E on real(empty) scraper flow.

## LAYER 6 — FRONTEND (React) repoint (the only user-visible change)
- `searchPeople` returns `{ searchJobUuid }` on miss. New `getSearchJob`.
- `SearchContext`, `SearchHistoryManager`, `SearchJobs`, converters, types, database.ts → poll
  `/api/search-jobs/{uuid}` only; remove scraper UUID/endpoints from UI + network.
- Terminal `succeeded` → refresh local people search once. `no_results`/`failed` → message.
- Gate: tsc + vitest green; no scraper UUID in any render/network.

## LAYER 7 — retirement + hardening
- Legacy `ScraperJobController` UI/endpoints removed (2026-09-19): routes `GET /api/scraper-jobs`
  and `GET /api/scraper-jobs/{scraperJob}` are commented out (class file kept for reference, like
  `LeadSearchController`); the React `SearchJobs.tsx` dead component, `getScraperJobs()`,
  `getScraperJobStatus()` and the `formatRelative` dependency were removed. Verified: no rendered UI
  / live caller used them; `tsc` clean; vitest 28 PASS; `route:list` no longer exposes `/scraper-jobs`.
- Confirm nothing user-facing references scraper UUIDs. Observe credits system + people intact.
  (Final full-regression + migration-rollback checks are NOT a requirement — removed 2026-09-19.)

---

## Ordering rationale (why this order)
- DB first (Layer 1) because every later layer reads/writes these tables; they are pure additions
  and can sit unused.
- Python promoter re-target (Layer 2) BEFORE the API (Layer 3) because the API exposes
  `promoted_data`; the API cannot serve what the worker doesn't yet produce.
- Laravel top layer (Layer 4) built behind a flag BEFORE the controller wiring (Layer 5) so the
  new path exists and is tested before it's reachable.
- Controller wiring (Layer 5) BEFORE React (Layer 6) so the backend contract is stable.
- React last because it is the only user-visible handoff; keep old scraper endpoints until L6 done.

## Notes
- Apply all migrations one at a time on local (Laragon) + prod in lockstep; server migrations dir
  empty → operator-executed, never blind `php artisan migrate`.
- Do not route users to new tables/flows until the runner+importer exist (L4/5).
- If any layer would require altering `people`/related tables → STOP and raise the gate first.

---

## AS-BUILT — REFREEZE (2026-09-10)

Status: the standalone scraper API is **WORKING and TESTED**. On Python side L0–L3 were executed,
operator-validated end-to-end via Postman (start → worker promotes → status → /results → job-scoped
ack). Several design alterations were made during that build; with the API validated we are
REFREEZING on the as-built reality. (Update 2026-09-19: Laravel L1a/L4/L5 + React L6 are now ALSO
implemented — see §7 below. L7 is RETIRED.) Deltas vs the original 2026-09-09 freeze:

1. **Bright Data submission endpoint is `/datasets/v3/trigger` (async), NOT `/scrape`.** Live-switched
   and tested; module docstring + test reconciled to it.
2. **L2 promoter writes `promoted_data`, never writes `people`/children.** ``DataPromoter`` emits the
   canonical output (people + child rows, deterministic ids) as JSON in `leads.promoted_data`; people
   population becomes the Laravel importer's job (L4), not Python's. Provably does not touch people.
3. **`download_status` is JOB-scoped on `scraper_jobs`, not per-record on `leads`.** Real job/snapshot
   API semantics (Apollo-style): a completed job is downloaded in bulk, and ack is per-JOB. Moved
   from `leads` to `scraper_jobs` (default `not_downloaded` | `downloaded`). Ack endpoint is
   `POST .../{ref}/acknowledgements` with NO body/list (whole-job).
4. **Dedicated empty scraper DB `psa_scraper_db`** (owner-created, granted to lalith). The dedicated
   scraper DB self-bootstraps its own `scraper_jobs`/`leads` schema (dedicated-DB form: NO cross-DB FK
   to Laravel `users`; keeps intra-DB `leads.scraper_job_id→scraper_jobs.id`). API + worker point at
   it via env `DB_DATABASE`. Default remains the shared DB.
5. **Execution order was L1b → L2 → L3a → L3b** (own-API + service fully tested before Laravel side and
   before full DB isolation). Final state equals the frozen SOT. The standalone API exposes the 4
   frozen endpoints (start/status/results/acknowledgements), stdlib http.server (no framework),
   internal bearer token (`SCRAPER_INTERNAL_TOKEN`), default bind 127.0.0.1:9800.

Operational note: API unit suite is 144 green. Run exactly ONE `scraper_api.py` on 9800 (multiple
stale servers with mismatched tokens caused intermittent 401s during validation).

6. **[L4 runtime fix 2026-09-10] Real-time poll-driven finalize.** Progress + completion were driven
   by the Laravel **minute** reconciler (`search-jobs:run`, `Schedule::command(...)->everyMinute()`),
   so React's ~3s poll of `search_jobs.progress` only moved ~once/min and completion waited up to a
   minute after the scraper finished. (Laravel 12 `schedule:work`/cron fire the scheduler only once
   per minute — sub-minute schedules don't speed it up.) Fix: `SearchJobController::show()` now calls
   `SearchJobRunner::finalizeIfReady($uuid)` before returning → re-syncs native provider progress on
   each poll, and the first poll that sees native `completed` does download → import into `people` →
   ack → `succeeded` IN THAT SAME RESPONSE. Completion import is overlap-safe (`DB::transaction` + `lockForUpdate`
   on the job row; idempotent importer). The `everyMinute()` reconciler remains only as a backstop
   for jobs no browser is polling. Live-verified on 2026-09-10 against real `psa_scraper_db` data
   (person `wasim-akram-cs` imported on first poll). Code: `SearchJobController`, `SearchJobRunner`;
   test `SearchJobRealtimePollTest`. See SEARCH_JOBS_ARCHITECTURE.md ADDENDUM for the full record.

---

## 7. AS-BUILT — Laravel L1a/L4/L5 + React L6 DONE, L7 RETIRED (status 2026-09-19)

The remaining layers of this plan are now implemented. Live end-to-end was verified by the operator
(search → scraper API → worker → promoted_data → Laravel import into people → ack → search_job
terminal) and re-confirmed as working on 2026-09-19.

- **L1a (Laravel DB) — DONE.** Migration `0001_01_01_000007_create_search_jobs_tables.php` creates
  `search_jobs`, `search_provider_attempts`, `search_job_subscribers`.
- **L4 (Laravel top layer) — DONE.** `app/Services/SearchJobs/`: `SearchProviderContract`,
  `OurScraperProvider` (HTTP to scraper API; sends `user_roll`), `SearchJobService`
  (canonicalize + active-fingerprint create/reuse), `SearchJobRunner` (`runJob` reconciler +
  `finalizeIfReady` poll path). Models `SearchJob`, `SearchProviderAttempt`, `SearchJobSubscriber`.
  `config/searchjobs.php`: base_url (default `http://127.0.0.1:9800`), per-provider safety timeout,
  token (fallback `SCRAPER_INTERNAL_TOKEN`, local `devkey123`), stale-job age (1h).
- **L5 (wiring) — DONE.** `PeopleController::search` people-miss → `SearchJobService::findOrCreate()`
  → returns `searchJobUuid` (with `jobUuid` alias during cutover). `GET /api/search-jobs` (index,
  owner+subscriber scoped, optional `?status=`) and `GET /api/search-jobs/{searchJobUuid}` (show).
  `LeadSearchController` `POST /leads/search` route is **commented out (retired)** — note: the class
  file still exists on disk.
- **L4 runtime fix — DONE (2026-09-10).** see §6 above.
- **L6 (React) — DONE.** `searchPeople` returns `searchJobUuid`; `SearchContext`,
  `SearchHistoryManager`, `database.ts` (`getSearchJobs`), `types/index.ts` poll `/api/search-jobs/*`
  only; legacy scraper-job polling removed from Search History. `SearchJobs.tsx` remains
  un-routed/dead. Verified: tsc clean, vitest 28 pass.
- **L7 (retirement + hardening) — RETIRED (2026-09-19).** Owner decision 2026-09-10 (Q3) was to
  LEAVE legacy `scraper-jobs` endpoints in place; this was reversed on 2026-09-19 once it was
  confirmed no rendered UI / live caller used them. Both `/api/scraper-jobs` routes are now commented
  out in `routes/api.php`; React `SearchJobs.tsx` (un-routed/dead) + `getScraperJobs()` /
  `getScraperJobStatus()` were removed; `formatRelative` moved to `src/utils/format.ts`. The
  `ScraperJobController` class + `ScraperJob`/`Lead`/`ScraperJobSubscriber` models remain on disk for
  reference (like `LeadSearchController`). Verified: `tsc` clean, vitest 28 PASS, `route:list` no
  longer exposes `/scraper-jobs`.

### Datastore note (2026-09-19)

`psascraper/.env` now sets `DB_DATABASE=psa_scraper_db` (dedicated scraper DB). Worker + scraper API
own `psa_scraper_db`; Laravel keeps `people_search_gui`; the ONLY bridge is the scraper API over HTTP
on :9800. The old runbook rule "worker + API + Laravel must share one DB" applied to the LEGACY
direct-DB endpoints and no longer applies to the Search-Jobs path. Revert value:
`DB_DATABASE=people_search_gui`.

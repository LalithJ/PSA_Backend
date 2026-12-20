# Provider-Service Integration (Laravel → psa_api_layer)

**Date:** 2026-09-23
**Status:** AUTHORITATIVE for step 7a. Supersedes any earlier description of Laravel
talking directly to the scraper API on the *user search-job path*.
**Owner decisions (2026-09-23):** recorded in §6.

> **Superseded elsewhere:** `SEARCH_JOBS_ARCHITECTURE.md` §1 / §3(c) and
> `L0_BASELINE_RECORD.md` describe `OurScraperProvider` as the bridge to the *scraper API*.
> On the user search-job path that is now SUPERSEDED — see the banners in those docs.
> They remain for history.

---

## 1. Ownership boundaries (explicit)

| Concern | Owner |
|---|---|
| Provider ORDER + fallback chaining | **Python service** (`DEFAULT_API_ORDER`) |
| Provider credentials (Prospeo etc.) | **Python service** (module-local env) |
| Vendor I/O | **Python service** only |
| Job orchestration / promotion to `promoted_data` | **Python service** |
| `search_jobs`, `search_provider_attempts`, subscribers, credits, UI | **Laravel** |
| The `people` domain (only writer) | **Laravel** |
| psascraper adapter (`own_provider`) | **Python service** (module; DISABLED until 7c) |

**Laravel must NOT contain:** an `OurScraperProvider` chain, a provider manager, or an
API-order map. One thin client, no ordering logic.

---

## 2. Laravel's single client

- Class: `App\Services\SearchJobs\PythonProviderServiceClient`
- Implements: `SearchProviderContract` (`start`, `status`, `results`, `acknowledge`)
- Target: `psa_api_layer` (config `provider_service.base_url`, default `http://127.0.0.1:9900`),
  `Authorization: Bearer <API_LAYER_INTERNAL_TOKEN>`.
- `OurScraperProvider` is **retired from the execution path**; kept only for rollback
  (not wired as the default). No provider manager is introduced.

---

## 3. Routes

| Method | Path | Purpose |
|---|---|---|
| POST | `/internal/jobs` | start a job from `criteria` |
| GET  | `/internal/jobs/{uuid}` | status |
| GET  | `/internal/jobs/{uuid}/results` | promoted results (visibility-gated) |
| POST | `/internal/jobs/{uuid}/ack` | job-scoped acknowledgement |

## 4. Payloads

**Start** — request (Laravel sends `criteria` ONLY; the service owns order):
```json
{ "criteria": { "name": "?", "title": "?", "company": "?", "location": "?" } }
```
Response `202`:
```json
{ "job_uuid": "<uuid>" }
```

**Status** `GET /internal/jobs/{uuid}` → `200`:
```json
{ "job_uuid": "...", "status": "pending|processing|awaiting|completed|no_results|failed|timed_out",
  "current_module": "prospeo", "current_class": "sync", "api_idx": 0,
  "error": null, "progress": {"phase": "...", "user_ref": null} }
```

**Results** `GET /internal/jobs/{uuid}/results`:
- `completed` → `200 {job_uuid, status, records:[{recordId, identityKey, promoted_data}]}`
- `no_results` → `200 {job_uuid, status, records: []}`
- non-terminal / failed / timed_out → `409 {error:"not_ready", job_uuid, status}`
- unknown → `404 {error:"not_found"}`

**Ack** `POST /internal/jobs/{uuid}/ack` → `200 {"acknowledged": true}` (job-scoped, idempotent).

## 5. Reference storage & the attempt table (owner decision 2026-09-23: option A)

**Python's `job_uuid` is stored in `search_provider_attempts.provider_reference`.**

- Laravel's `search_jobs` schema is **UNCHANGED** — no `provider_reference` column is added.
  This preserves the frozen Laravel schema (L1a), `SearchJobRunner::referenceAndAttempt()`
  (which reads the reference from the attempt), the `UNIQUE(provider_reference)` constraint,
  and the hand-built test schemas — with no migration.
- From **Laravel's perspective there is ONE provider: the Python service.**
- `search_provider_attempts` is retained as the **existing reference/attempt bookkeeping
  layer** — it is NOT a Laravel-side provider chain, manager, or order map. Its
  `sequence`/per-attempt columns remain inert bookkeeping for a single in-flight attempt;
  provider order/fallback lives entirely in Python.

`SearchJobService::createAttempt` writes `attempt.provider_reference = resp['job_uuid']`.

## 5a. Status mapping (Laravel)

| service status | Laravel action |
|---|---|
| `pending`, `processing`, `awaiting` | keep job `processing`; copy progress |
| `completed` | fetch `/results`; import `promoted_data` via `PromotedDataImporter`; ack |
| `no_results` | terminal `no_results` (no import, no results fetch) |
| `failed`, `timed_out` | terminal `failed` (surface `error`) |
| `/results` `409 not_ready` | treat as empty (defensive; never crash) |

`search_provider_attempts.provider_reference` = the returned `job_uuid` (see §5; `search_jobs`
is UNCHANGED — no `provider_reference` column).

## 6. Owner decisions (2026-09-23)

1. Laravel has ONE provider client (`PythonProviderServiceClient`); `OurScraperProvider` retired
   from the execution path.
2. Provider ordering/fallback owned by Python; **no Laravel-side provider map**.
3. Laravel sends only `criteria`; the service resolves its configured default order.
4. Laravel maps the statuses exactly as §5a; stores the Python `job_uuid` in
   `search_provider_attempts.provider_reference` (§5). `search_jobs` is unchanged; no
   `search_jobs.provider_reference` column is added.
5. Laravel remains the only writer of `people`.
6. `own_provider` stays disabled until psascraper 7b is complete and verified.

## 7. Rollout & rollback

- **7a (this step):** Laravel points its single client at the service. `own_provider` ABSENT
  from `DEFAULT_API_ORDER`. psascraper untouched.
- **7b:** psascraper `/results` returns `normalized_data` (service-side change). NOT started yet.
- **7c:** enable `own_provider` in `DEFAULT_API_ORDER` after 7b verification.

**Rollback (7a):** point config back to the scraper API base_url + restore the
`OurScraperProvider` default. Because the old class is retained and the contract is unchanged,
rollback is a config + one-line default swap, no data migration.
**Rollback (after 7c):** remove `own_provider` from `DEFAULT_API_ORDER` FIRST, then revert 7b.

## 8. Availability / failure behavior

- Provider unreachable or a transient 5xx/timeout → Laravel keeps the job running (no Laravel
  retry); the reconciler tick / poll path retries naturally.
- Provider status `404 not_found` → Laravel terminally fails the job and clears
  `active_fingerprint`; the provider job reference is definitively gone, not temporarily
  unavailable. The SAME applies to a `404` on `/results` (the job vanished between the
  status and results calls): `PythonProviderServiceClient` raises
  `ProviderJobNotFoundException` for a 404 on BOTH calls, and `SearchJobRunner` maps it to
  terminal `failed` (`provider_job_not_found`) in both places — never a transient keep-running.
- A vendor redirect is rejected by the Python HTTP client and becomes a provider failure,
  never a successful empty-result response.
- Ack failure is tolerated (idempotent re-import + re-ack on a later tick).

The Option-A reference-storage exception is intentional for 7a and is authoritative here:
the cross-service architecture retires Laravel-side provider chaining, while this release
retains the existing Laravel attempt row solely as reference/attempt bookkeeping.

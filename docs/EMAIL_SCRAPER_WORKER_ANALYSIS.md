# Email Scraper Worker Analysis — v1.0 — agent007

> **Status (2026-12-23):** the worker has been hardened (item j). The findings below
> describe the pre-hardening script at `M:\Projects\python\emailscraper\email_scraper.py`;
> the tracked copy is now `python/email_scraper.py` in this repo. See **Hardening (item j)**
> at the end for what changed.

**Date:** 2026-12-23
**Subject:** `M:\Projects\python\emailscraper\email_scraper.py` (single script, not a git repo, 9,625 bytes)
**Scope:** READ-ONLY analysis. No Python code changed. Answers the four reviewer questions
plus the reconciler interaction.

All line numbers refer to `email_scraper.py` as of 2026-12-22 07:45.

---

## 1. How does it claim a job? Is the claim atomic?

**No — NOT ATOMIC.** (VERIFIED, `process_pending_jobs()`, lines 175 and 208)

```sql
-- line 175 (plain SELECT, no FOR UPDATE, no SKIP LOCKED)
SELECT * FROM email_scraper_jobs WHERE status = 'pending' ORDER BY id ASC LIMIT 1

-- line 208 (no `AND status = 'pending'` guard)
UPDATE email_scraper_jobs SET status = 'processing', progress = 50 WHERE id = %s
```

- There is no conditional claim (`UPDATE ... WHERE id = ? AND status = 'pending'` with a
  row-count check), no `SELECT ... FOR UPDATE`, no `SKIP LOCKED`, no lease/owner column.
- The gap between line 175 and line 208 is several DB round-trips (leads lookup, prints),
  so the window is wide.

**Two workers:** both can select the same `pending` row, both fetch the lead, both run the
paid provider call, both `UPDATE` the same row. Last write wins. Duplicate provider spend
per job is possible; no crash or corruption.

## 2. What happens if it dies mid-job?

**The row stays `processing` FOREVER.** (VERIFIED)

- The worker only ever selects `status = 'pending'` (line 175), so it never retries or
  reclaims a `processing` row. There is no heartbeat, no lease expiry, no reclaim path in
  the Python worker.
- Exceptions in `process_pending_jobs()` are printed and swallowed (line 233
  `except Exception as e: print(f"Error: {e}")`); the connection/cursor are not closed and
  the row keeps whatever status it had (usually `processing`).
- A provider call that hangs is unrecoverable for that worker: `requests.post` at line 118
  has **no** `timeout=` argument. The `"timeout": 300` at line 106 is a *payload field*
  sent to Anysite, not a requests timeout. The single-threaded loop blocks indefinitely.

**Who recovers it:** only the Laravel reconciler (`email-scraper:reconcile`), and only
while a `held` reveal hold still exists for that job. The reconciler's timeout branch acts
on `status IN ('pending', 'processing')` (`ReconcileEmailScraperJobs::reconcileOne`), so it
covers both statuses the worker writes before completion. A job whose hold was already
released/captured (or that has no hold) is never revisited and stays `processing` forever.

## 3. Which statuses does it write? Does the reconciler's timeout branch cover them?

| Status written | Where | progress | Other columns |
|---|---|---|---|
| `processing` | line 208 | 50 | none |
| `completed` | line 223 | 100 | none |
| `failed` | line 201 (no lead URL) and line 226 (no value) | 100 | none |

- It **never** writes `error_message`, `started_at` or `completed_at`.
- The reconciler's timeout branch covers `pending` and `processing` → **covered**.
- **Gap (VERIFIED):** `ReconcileEmailScraperJobs::logCompletedAfterRelease()` filters on
  `whereNotNull('j.completed_at')` and `j.completed_at > h.released_at`. Because the worker
  never sets `completed_at`, that log never fires for a job completed by the real worker —
  only for rows where something else stamped `completed_at` (e.g. a test). The queued TTL
  split (Task 2 item a) still protects the credit, but the "late completion" visibility
  line is effectively dead for production worker rows until the worker (or the reconciler)
  stamps `completed_at`.
- On success the worker writes `people.email` / `people.phone` as a **JSON array string**
  (`json.dumps(list)`, line 221), e.g. `["a@b.com"]` — even for `phone`.
- Provider path: Prospeo is disabled (commented out at line 213); only Anysite is called
  (line 216). Anysite 429 → `sleep(60)` → returns `None` → job `failed` (line 115).

## 4. Throughput per worker per minute

**Single-threaded, one job per iteration, `time.sleep(3)` after every iteration**
(`__main__`, lines 237-239).

- Busy: `1 job / (provider latency + 3 s)`. Upper bound if latency → 0: **20 jobs/min**
  (60 / 3). With a 2 s provider latency: ~12 jobs/min. With a 10 s latency: ~4.6 jobs/min.
- Idle: polls every 3 s (20 polls/min), no work done.
- Worst case: an unbounded provider hang (no requests timeout, see §2) blocks the worker
  entirely until the TCP stack or the provider gives up.
- One `SELECT` + one `UPDATE` per job plus a `leads` lookup; no batching, no concurrency.

## 5. Other verified facts

- Hardcoded secrets in the file (Prospeo key line 9, Anysite token line 10, DB password
  line 16) — already on the owner rotation list; not reproduced here.
- `leads` lookup is `WHERE linkedin_slug = person_id` (line 191); no lead row → job
  `failed` with no `error_message` (line 201).
- No `error_message` on any failure path → the UI's error text is always empty for
  worker-failed jobs.

## Answers summary

| Question | Answer |
|---|---|
| Atomic claim? | No — plain SELECT then unguarded UPDATE; two workers can run the same job. |
| Dies mid-job? | Row stuck `processing` forever; only the reconciler (while a hold is held) recovers it. |
| Statuses vs reconciler | Worker writes `processing`/`completed`/`failed`; timeout branch covers `pending` + `processing`. `completed_at` is never written → `logCompletedAfterRelease` cannot see worker completions. |
| Throughput | ≤ 20 jobs/min per worker (1 job per latency + 3 s); unbounded hang risk (no requests timeout). |

---

## Hardening (item j)

The tracked worker now lives in the repo at `python/email_scraper.py`; the deployed copy at
`M:\Projects\python\emailscraper\email_scraper.py` is kept byte-identical.

**Secrets:** none in the repo. The script reads `DB_HOST`, `DB_PORT`, `DB_USER`, `DB_PASSWORD`,
`DB_NAME`, `PROSPEO_API_KEY`, `ANY_SITE_ACCESS_TOKEN` from the environment. Set them before
running (the old hardcoded values are on the owner rotation list).

| Item | Change |
|---|---|
| j.1 | `requests.post(..., timeout=(10, 120))` on both providers; timeouts / 429 / HTTP errors raise `ProviderError` → job `failed` + `error_message`. |
| j.2 | `claim_next_job()`: candidate SELECT then `UPDATE ... SET status='processing', progress=50, started_at=NOW(), updated_at=NOW() WHERE id=? AND status='pending'`; proceeds only when `rowcount == 1`. |
| j.3 | `finish_job()`: every exit path writes `completed_at` and `updated_at`; failures write `error_message`; success clears it. Unhandled exceptions mark the claimed job `failed` — never left `processing`. |
| j.4 | Heartbeat thread touches `updated_at` every `HEARTBEAT_INTERVAL_SECONDS` (default 30 s) while the provider call runs, so the reconciler's 10-minute running lease reflects liveness. |
| j.5 | `main()` loop with `POLL_INTERVAL_SECONDS` (default 3 s) + 0–25 % jitter, `WORKER_ID` in logs. Safe for N workers thanks to j.2. |
| j.6 | Per-job provider latency log line (see below). |
| l.4 | Anysite 429: bounded retry (`PROVIDER_MAX_ATTEMPTS`=4) with exponential backoff (2s, 4s, 8s; `Retry-After` honoured, clamped to `PROVIDER_BACKOFF_MAX_SECONDS`=60s). The heartbeat keeps the lease alive while waiting. Per-worker provider concurrency cap `MAX_CONCURRENT_PROVIDER_CALLS`=1 enforced by a semaphore. |

### Running 2–3 workers

Workers are stateless and claim atomically, so run as many as the provider rate limit allows:

```bash
# Linux / WSL — three workers in the background
WORKER_ID=w1 python python/email_scraper.py &
WORKER_ID=w2 python python/email_scraper.py &
WORKER_ID=w3 python python/email_scraper.py &
```

```powershell
# Windows PowerShell — one worker per window
$env:WORKER_ID = "w1"; python python\email_scraper.py
```

Set the DB and provider env vars once (in the shell or a `.env` loader you control; do not commit
it). A worker that dies mid-job leaves the row `processing`; the Laravel reconciler recovers it
once the running lease (`max(started_at, updated_at) + 10 min`) expires — with the heartbeat
running, that is ~10 min after the last beat.

### Tests

`python -m unittest discover -s python/tests -v` — 19 tests (18 unit + 1 opt-in MySQL smoke
skipped unless `PSB_TEST_MYSQL=1`), no network. The MySQL smoke test
(`test_multiworker_mysql.py`, 3 real worker processes × 10 jobs) creates and drops its own
database.

Real-MySQL smoke run:
`PSB_TEST_MYSQL=1 python -m unittest discover -s python/tests -p test_multiworker_mysql.py -v`
(uses DB_HOST/DB_PORT/DB_USER/DB_PASSWORD/DB_NAME; defaults root@127.0.0.1, db
`people_search_gui_worker_test`).

### Provider latency (j.6)

Each job now logs one line:
`[ts] <WORKER_ID> job=<id> provider=anysite latency_ms=<n> outcome=ok|empty|error`.

**Observed p50/p95: NOT AVAILABLE.** No worker log file exists (the pre-hardening script only
printed to stdout and nothing captured it; `M:\Projects\python\emailscraper\` holds only the
script). Once the worker runs with stdout captured, size workers as
`ceil(arrival_rate_per_min * (p95_latency_s + poll_interval_s) / 60)` per worker, and keep the
provider's concurrency limit (Anysite/Prospeo rate limits) as the hard cap.


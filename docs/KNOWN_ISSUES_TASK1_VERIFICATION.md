# Task 1 — Known-Issue Verification — v1.0 (HEAD b6b8f80) — agent007

**Date:** 2026-12-23
**Scope:** VERIFY ONLY. No application code changed. Reproducers live in
`tests/Feature/KnownIssueReproTest.php`, tagged `#[Group('known-issue')]`.
Run: `php vendor/bin/phpunit --group known-issue` → **15 tests, 92 assertions, green**
(each test asserts the CURRENT behaviour; a failure means the code changed and the finding
must be re-reviewed).

**Verdict legend:** REPRODUCED (defect exists as suspected) · NOT REPRODUCED (suspected
defect does not exist / works correctly) · PARTIAL · NOT TESTED.

---

## A. Hold TTL runs from job creation

**REPRODUCED.** `test_A_hold_ttl_released_while_job_queued_then_late_completion_is_silently_dropped`

- Hold `expires_at = now + 15 min` is set when the job is created
  (`ContactRevealController.php:224`, `config/credits.php` `reveal_hold_ttl_minutes`).
- After 16 min the reconciler marks the job `failed` and releases the hold
  (`ReconcileEmailScraperJobs.php` — `status === 'failed'` branch and `expires_at < now` branch).
- When the worker later sets `completed` + writes `people.email`, the next reconcile does
  nothing (hold is already `released`; `reconcileOne` only acts on `held` holds).
- **User ends up with:** 1 credit refunded, **no reveal row**, job status silently flipped
  `failed → completed`, **no log, no alert, no dead-letter row**.
  Evidence: `RevealedContact::count() === 0`, `reveal_monthly_credits === 1`,
  `email_scraper_jobs.status === 'completed'`, `payment_unfulfilled_events === 0`.

## B. Worker claim atomicity

**PARTIAL — REPRODUCED (no claim) / NOT REPRODUCED (stuck 'processing').**

- `test_B_no_claim_two_workers_both_fetch_results_only_one_imports`: two overlapping
  workers both call `status()` and both call `results()` (2 provider downloads for 1 job).
  Only the row lock in `SearchJobRunner::consumeCompleted()` prevents a double import
  (imports = 1). There is **no claim/lease**: `RunSearchJobs.php` selects non-terminal
  jobs with no lock and `SearchJobRunner` never transitions the row to a claimed state.
- `test_B_a_worker_that_dies_mid_flight_leaves_no_lease_and_job_stays_running`: Laravel
  never writes a `processing` status on `search_jobs`; a killed worker leaves the job
  `running` and the next tick re-polls (no stuck `processing` row exists).
- **Throughput/min: NOT TESTED** (needs a live provider; structural fact: one scheduler
  tick per minute, sequential loop, `--limit=50`).

## C. Concurrency / wasted work

- **20 discovery requests, 1 credit:** `test_C_one_credit_and_20_discovery_requests_yield_one_job_one_hold`
  → 1 job, 1 hold, 19 × 202 "already in progress", credits 0. (Sequential loop in the test;
  true parallel is serialized by the `users` row lock in `processDiscovery()` — LIKELY,
  not race-tested.)
- **Running discovery + direct reveal elsewhere:** `test_C_one_credit_held_by_running_discovery_blocks_direct_reveal_elsewhere`
  → **REPRODUCED**: the reserved credit makes the direct reveal of a different person 403.
- **1 AI credit + 10 generates:** `test_C_one_ai_credit_and_10_generates_make_10_provider_calls`
  → **REPRODUCED**: **10 provider calls** for 1 credit; 1 message, 9 × insufficient-credits
  failures after the provider already ran (`MessageGenerationService.php:71` provider call,
  `:82` charge).

## D. Reconciler resilience + scheduler overlap lock

- **One failing hold:** `test_D_one_failing_hold_does_not_block_the_rest_of_the_batch`
  → **NOT REPRODUCED** (works). A thrown `releaseHold` on hold #1 is caught in the
  per-hold `try/catch` (`ReconcileEmailScraperJobs::handle`), hold #2 is still released.
- **withoutOverlapping expiry:** `test_D_scheduled_commands_use_the_default_1440_minute_overlap_lock`
  → **REPRODUCED**: `routes/console.php:22,35` call `withoutOverlapping()` with no argument,
  so the mutex expiry is the Laravel default **1440 minutes (24 h)**. A crashed run blocks
  the command for a day.

## E. SALE / BILL credit semantics

- **BILL sets, does not add:** `test_E_bill_sets_monthly_credits_instead_of_adding_and_repeats_idempotently`
  → **REPRODUCED**: 250 credits left → BILL → 300 (unused credits wiped; `JvzooIpnProcessor.php:304`).
  A second distinct BILL keeps 300 (no stacking).
- **BILL for a suspended user:** `test_E_bill_clears_a_refund_suspension_and_never_sets_reset_timestamps`
  → **REPRODUCED**: RFND sets `suspended_at`, a later BILL clears it
  (`JvzooIpnProcessor.php:315`). No `suspended_reason` column exists.
- **BILL after expiry:** `test_E_bill_after_expiry_extends_from_now` → extends from `now()`
  (30 days from the BILL), not from the old expiry. (`JvzooIpnProcessor.php:284`).
- **`last_credit_reset_at` / `ai_gen_last_reset_at`:** **never read or written** anywhere.
  Only occurrences: `app/Models/User.php:33-34,50-51` (fillable/casts) and
  `database/migrations/0001_01_01_000001_create_users_and_plans_table.php:44,51`.
  Asserted null after SALE + BILL.

## F. Drift check + capture/release races

- **No drift-check command:** `test_F_no_credit_drift_check_command_exists` → **REPRODUCED**:
  no artisan command name contains `credit` (no `credits:health`, no drift check).
- **Capture + release on the same hold:** `test_F_capture_then_release_on_the_same_hold_is_idempotent`
  and `test_F_release_then_capture_on_the_same_hold_is_idempotent` → **NOT REPRODUCED**
  (works): both take `lockForUpdate()` on the hold row and re-check `status === held`;
  second call returns null/false, no double refund. (Row-lock ordering verified in code;
  not race-tested with two real connections.)
- **releaseHold with missing user:** `test_F_release_hold_for_missing_user_still_writes_a_refund_ledger_row`
  → **REPRODUCED**: `CreditService.php:214` guards the wallet increment with `if ($user)`
  but still inserts the `reveal_credit_refund` ledger row (:222). With the user row gone the
  FK rejects the insert (SQLSTATE 1452) → exception, hold stays `held`, refund ledger row
  count 0. A retrying reconciler hits the same failure forever.

---

## Not reproduced (no defect found)

| Suspected problem | Test | Result |
|---|---|---|
| Reconciler one bad hold blocks the batch | `test_D_one_failing_hold_does_not_block_the_rest_of_the_batch` | NOT REPRODUCED — per-hold try/catch works |
| Capture/release double-refund on same hold | `test_F_*_on_the_same_hold_is_idempotent` (×2) | NOT REPRODUCED — idempotent via row lock + status re-check |
| Stuck `processing` search job after kill | `test_B_a_worker_that_dies_mid_flight_leaves_no_lease_and_job_stays_running` | NOT REPRODUCED — no `processing` status is written |
| Repeated BILL stacks credits | `test_E_bill_sets_...` | NOT REPRODUCED — stays at plan amount |

## Notes / environment

- Local MySQL (Laragon 8.4) was not running at session start; started with
  `mysqld.exe --defaults-file=...\my.ini`. Test DB `people_search_gui_test`.
- Only files added: `tests/Feature/KnownIssueReproTest.php`, this doc.
- **Full suite:** `php vendor/bin/phpunit` → **369 tests, 2176 assertions, OK, exit 0**
  (8:54; 1 PHPUnit deprecation, pre-existing).

## Handoff status

- **Done:** Task 1 verification (A–F). 15 reproducers under `@group known-issue`
  committed in `378e1c6`; full suite green. No app code changed.
- **Open:** Task 2 fixes (7 items) await reviewer confirmation. Unconfirmed items 7
  (atomic stale-'received' claim — already present in `JvzooIpnController::claimStaleEvent`,
  `jvzoo:events` command exists, strict payload alerts exist, `docs/JVZOO_FIRST_SALES.md`
  exists — needs reviewer re-check).
- **Next:** on reviewer go-ahead, Task 2 item 1 (BILL `$base` inside the lock) with a
  two-process test; then items 2–6.

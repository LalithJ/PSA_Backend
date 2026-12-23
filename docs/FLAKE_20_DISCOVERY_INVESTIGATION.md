# Flake Investigation — test_parallel_20_discovery_requests_at_one_credit — v1.0 — agent007

**Date:** 2026-12-23
**Subject:** intermittent failure of
`Tests\Feature\RevealConcurrencyTest::test_parallel_20_discovery_requests_at_one_credit_create_one_job_and_one_hold`

## Symptom

Occasionally 1–3 of the 20 child processes reported
`{"status":0,"raw":"","stderr":"","exit":0}` and the test failed on
`every request must be 202 (already in progress)`.

## Investigation

| Step | Result |
|---|---|
| 30× loop of the single test | reproduced; failures seen at run 5, 2, 10 and 7 in separate loops (~4 failures in ~64 runs) |
| `SHOW ENGINE INNODB STATUS` right after a failure | **no `LATEST DETECTED DEADLOCK` section**, no lock-wait entry — **not a DB deadlock** |
| Child diagnostics (per-child result file + `.start` marker + exit code + stderr) | failing child: `exit=0`, stdout empty, stderr empty, **`started=false`** |

`started=false` means the child exited **before executing its first statement** — it never
reached `require vendor/autoload.php`.

## Root cause

`RevealConcurrencyTest::childScript()` generated the child script at a single shared temp path
(`%TEMP%\psb_child_http.php`) and **rewrote that file with `file_put_contents()` (truncate +
write) for every one of the 20 children**. The earlier children start up and read the file
while later iterations are truncating/rewriting it. A child that reads the file inside the
truncate window gets an **empty PHP file**, which PHP executes as a no-op → exit code 0, no
stdout, no stderr. That matches the signature exactly.

It is **not** a lock-order or retry problem: the application lock order (user row → hold row)
is consistent, no deadlock was recorded, and the failure is in the test harness, before any
Laravel code runs.

## Fix (test harness only, no app code changed)

- `childScript()` now writes the script **once per kind per process** and **atomically**
  (`file_put_contents` to a temp name + `rename()`).
- `spawnParallel()` records the child's exit code and stderr and falls back to a per-child
  result file written by the child, so a future empty-output failure reports the real cause
  instead of `{"status":0}`.

## Verification

- After the fix: **30/30 consecutive passes, 0 failures** of the single test.
- `RevealConcurrencyTest` (all 4 tests) passes.

## Not changed

No application code was modified; the earlier `propose the fix` rule was respected — the
cause was identified and reported before any change, and the change is confined to the test
harness.

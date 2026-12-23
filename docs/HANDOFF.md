\# HANDOFF (read this first, then work ONE item at a time)



Repo: M:\\Projects\\Laravel\\PSA\\PSA\_Updated\_Version\\psb

Branch: audit/credit-flow-verification (unpushed; latest commit f1abbce)



\## Context

Dissemify (B2B lead-intelligence SaaS). Laravel 12 backend (psb), React SPA, Python scraper.

Launch via JVZoo around Dec 31 - Jan 2. An independent reviewer (Claude) verifies by running

code and diffs, and checks the evidence in your reports.



\## Settled decisions (do not reopen)

\- Stripe = top-ups only. Main plans = JVZoo only. Do not re-add Stripe subscriptions.

\- JVZoo is the only way to buy plans. Registration closed. No free plan.

\- Starter 463081: $3 / 7 days, then $15/month. Pro upsell 470785: $39/month (cancels Starter).

\- Enterprise $79 = future direct Stripe flow. Leave config commented out.

\- Top-ups stay on Stripe. Reveal and AI wallets are separate.

\- JVZIPN v1. Refund/chargeback/INSF suspend immediately. CANCEL-REBILL keeps access until expiry.

\- Reveal credits: hold -> capture | release. Direct reveal charges 1 credit at click.

\- Queued hold TTL 60 min; running lease 10 min (started\_at / updated\_at); late completion is logged.



\## Status

Task 1 (verify only): DONE. See docs/KNOWN\_ISSUES\_TASK1\_VERIFICATION.md and

tests/Feature/CreditFlowRegressionTest.php (group known-issue).



Task 2 (fixes), commits on this branch:

\[x] a. Reconciler: queued TTL vs running lease, completed\_after\_release log (343cccb)

\[x] b. bill(): $base computed from the row read under the lock (278d4e6)

\[x] c. suspended\_reason; BILL clears only INSF suspensions (332e09e)

\[x] d. withoutOverlapping(10) on both scheduled commands

\[x] e. releaseHold(): missing-user branch, no retry loop

\[x] f. person\_id JSON int vs string lookup test (e75a700)

\[x] g. AI generation: balance pre-check, reserve credit before provider call (e5acf32)

\[x] h. Repo hygiene: DONE. database/database.sqlite and backups/*.sql were already untracked + ignored (database/.gitignore, /backups/). Untracked via git rm --cached + added to .gitignore: _ide_helper.php, _ide_helper_models.php, local_schema.json, _l0_laravel_tests.txt, database/schema/mysql-schemaBack.zip, database/schema/mysql-schema.old.sql, tests/_dbdiag.php. Deleted the 0-byte stray `store($request`. Kept database/schema/mysql-schema.sql (Laravel schema dump, loaded by migrate).

\[x] i. Reviewer follow-ups: DONE.

&#x20;      1. email\_scraper.py answers: docs/EMAIL\_SCRAPER\_WORKER\_ANALYSIS.md (e5933bd). Claim is NOT

&#x20;         atomic; death leaves the row `processing` forever; writes processing/completed/failed and

&#x20;         never completed\_at; throughput <= 20 jobs/min/worker.

&#x20;      2. Real two-process parallel tests verified and hardened to assert distinct child PIDs

&#x20;         (25add58): RevealConcurrencyTest (20 discovery @ 1 credit; capture vs release).

&#x20;      3. logCompletedAfterRelease() wrapped in try/catch + cache-failure regression test (43e8700).

\[x] j. Harden email\_scraper.py: DONE (c3a95c0, ff79eaf, e480027, a810558, 7e0c1a7, 0fbcb17).

&#x20;      Tracked copy: python/email\_scraper.py (+ python/tests, 14 unittest cases, no MySQL/network);

&#x20;      deployed copy at M:\Projects\python\emailscraper\email\_scraper.py mirrored byte-identical.

&#x20;      j.1 requests timeout (connect 10s, read 120s) + ProviderError -> failed + error\_message;

&#x20;      j.2 atomic claim (conditional UPDATE, rowcount==1); j.3 completed\_at on every exit path,

&#x20;      error\_message on failure, unhandled exceptions -> failed; j.4 heartbeat touches updated\_at;

&#x20;      j.5 N-worker poll loop (jitter, WORKER\_ID) + run docs; j.6 latency\_ms log per job

&#x20;      (no worker logs existed -> p50/p95 NOT AVAILABLE). Secrets are env-only (DB\*, PROSPEO\_API\_KEY,

&#x20;      ANY\_SITE\_ACCESS\_TOKEN); no real secrets in the repo. Run tests:

&#x20;      python -m unittest discover -s python/tests -v.

\[x] k. 20-different-contacts-at-1-credit parallel test: DONE (9e4c2d3). RevealConcurrencyTest:

&#x20;      1 job, 1 hold, 1x202 + 19x403, 20 distinct child PIDs.

\[x] l. Flake hunt + multi-worker + late completion + 429: DONE.

&#x20;      1. (54b5ec6) docs/FLAKE\_20\_DISCOVERY\_INVESTIGATION.md: NOT a DB deadlock (InnoDB status

&#x20;         clean). Cause: childScript() rewrote one shared temp PHP file 20x (truncate+write);

&#x20;         a child reading it in the truncate window ran an empty file -> exit 0, no output.

&#x20;         Test-harness fix only (write once + atomic rename). 30/30 passes after.

&#x20;      2. (e6737fb) python/tests/test\_multiworker\_mysql.py: 10 jobs, 3 real worker processes,

&#x20;         fake sleeping provider -> each job processed exactly once (opt-in PSB\_TEST\_MYSQL=1).

&#x20;      3. (aebedeb) RevealHoldTest E2E: lease timeout -> failed + refund; in-flight worker then

&#x20;         writes completed + completed\_at; refund stands, no reveal, log fires once.

&#x20;      4. (100a095) 429: bounded retry (4 attempts, 2/4/8s backoff, Retry-After clamped to 60s)

&#x20;         inside the lease; per-worker provider concurrency cap (MAX\_CONCURRENT\_PROVIDER\_CALLS=1).

\[x] m. Expired AI holds + top-up direct-add: DONE.

&#x20;      1. (145fd7b) ai-holds:release-expired: refunds held ai\_gen holds past expires\_at to the same

&#x20;         wallet; never releases a hold with a completed message; idempotent; per-hold try/catch;

&#x20;         scheduled every minute with withoutOverlapping(10). Tests: crash-sim -> travel -> run ->

&#x20;         balance restored + ai\_gen\_credit\_refund row (AiHoldReconcileTest, 6 tests).

&#x20;      2. (539efe2) TopUpService::purchase() refuses direct-add (payment\_gateway\_required=false)

&#x20;         unless caller is admin (ADMIN\_EMAILS) or config('topup.allow\_direct\_add') (default

&#x20;         false, config/topup.php). Existing direct-purchase test flipped to expect 422; admin and

&#x20;         flag-on tests added.

\[x] n. FINAL top-up catalog: DONE (9d60b40 seeder, 0216ef1 tests, 6c88104 docs).

&#x20;      reveal 50/100/300/1000 (\$5/\$9/\$25/\$75), ai_gen 200/600/2000 (\$5/\$7/\$16); all

&#x20;      payment\_gateway\_required=true; stripe\_price\_id from config('topup.prices')

&#x20;      (STRIPE\_TOPUP\_PRICE\_\<WALLET\_N\> env, blank default); active only with a price id.

&#x20;      Seeder idempotent on (wallet,credits), never blanks a stored id, deactivates old rows

&#x20;      (keeps them). Local dev DB people\_search\_gui seeded: 7 final (inactive, no env ids) +

&#x20;      4 old-only rows deactivated. Runbook: docs/TOPUP\_PACKAGES\_RUNBOOK.md.

&#x20;      Tests: TopupPackageSeederTest (6), TopUpFeatureTest (19), StripeCheckoutWebhookTest (26 after item o).

\[x] o. Stripe webhook amount/price verification: DONE (951d1f7).

&#x20;      checkout.session.completed top-up: verifies paid price id (line_items or Stripe

&#x20;      allLineItems fallback) == package.stripe_price_id AND amount_total == price*100.

&#x20;      Mismatch -> no credit, Log::warning + unfulfilled record (alerts OPS\_ALERT\_EMAIL,

&#x20;      ids only), reason price\_mismatch / amount\_mismatch. Replays stay uncredited.

&#x20;      Tests: 4 new (mismatch price, mismatch amount, both match credits once, replay after

&#x20;      mismatch); existing happy-path events updated with amount\_total/line\_items.

&#x20;      FULL PHP suite: 407 tests, 2474 assertions, OK, exit 0 (10:49).

&#x20;      Python: 19 tests OK (1 skipped, opt-in MySQL); MySQL smoke 1 test OK.

\[x] q. Harden the item-o webhook check: DONE (f8b9a3e).

&#x20;      Line-items lookup failure (network/rate limit/missing secret) now throws -> handle()

&#x20;      releases the event claim + returns 5xx (no dead-letter); only a successful lookup

&#x20;      with a different price id dead-letters. Compares amount\_subtotal (not amount\_total)

&#x20;      to price*100 and requires currency usd (reasons: price/currency/amount\_mismatch).

&#x20;      Tests: lookup exception -> 5xx, no credit, no unfulfilled, claim released, retry

&#x20;      credits once; discounted session (subtotal 900, total 500) credits; wrong currency ->

&#x20;      unfulfilled currency\_mismatch. StripeCheckoutWebhookTest 29 tests, 132 assertions OK.

&#x20;      Full PHP suite NOT re-run after q (last full run: 407 tests OK at item o).

\[x] p. One-time migration deleting the retired top-up packages: DONE.

&#x20;      migration 2026\_12\_23\_000002\_delete\_retired\_topup\_packages deletes (reveal,10),

&#x20;      (reveal,200), (ai\_gen,50), (ai\_gen,500) only when is\_active=0; idempotent; final seven

&#x20;      untouched. Test: TopupPackageRetiredCleanupTest (3 tests) - 11 rows -> 7, rerun no-op,

&#x20;      active retired row kept. Local dev DB people\_search\_gui migrated: 7 rows left.

\[x] r. Search/import hardening: DONE.

&#x20;      1. (e0b74fa) client results() 409 not_ready -> ProviderResultsNotReadyException; runner

&#x20;         keeps the job running (note results\_not\_ready, fingerprint intact). Test: 409 then 200 ->

&#x20;         succeeded, not no\_results, fingerprint released only on success.

&#x20;      2. (1a71fa6) importer: per-record savepoint + try/catch; existing linkedin\_url with a

&#x20;         different id -> skip record (no duplicate, no clobber); missing first/last name -> skip;

&#x20;         non-null email/phone never overwritten with null. Tests: 3 added.

&#x20;      3. (f94d8dd) runner counts importer failures on attempt metadata.import\_failures, fails

&#x20;         terminally at config('searchjobs.import\_failure\_limit', 3); stale\_job\_age\_seconds

&#x20;         default 3600 -> 1800 (30 min). Test: 3 failing ticks -> failed.

&#x20;      4. (4a3e04d) 2026\_12\_21\_000003 FK migration guarded for non-MySQL; schema dump

&#x20;         synced to ON DELETE RESTRICT; MigrationsTest asserts dump + live FK.

&#x20;      DEFERRED (Stripe subscription campaign): annual billing in applySubscription + guards.

\[x] s. Known-people batches + stale fence: DONE.

&#x20;      1. (b245f20) importer counts an existing linkedin\_url person as PRESENT (importPayload true)

&#x20;         so a batch of only known people is succeeded (result\_count = records), never no\_results;

&#x20;         no duplicate rows. Tests: importer batch (3 counted, 2 new rows) + runner e2e

&#x20;         (2 existing people -> succeeded, 2 result\_count).

&#x20;      2. (7f8d068) provider duration: dev DB max observed 450 s (7.5 min, n=46, avg 108 s);

&#x20;         possible max = provider service JOB\_MAX\_WAIT\_SEC 1800 s (async deadline -> timed\_out).

&#x20;         The 1800 s stale fence equalled that deadline and starts earlier -> COULD cut off a

&#x20;         legitimate job. Default raised to 2400 s (1800 + 600 margin); config comment + doc

&#x20;         updated; test asserts default > 1800.

\[x] u. Retire Stripe subscriptions (plans = JVZoo only; Stripe = top-ups only): DONE (aeb69f5).

&#x20;      Archive tag: archive/stripe\-subscriptions\-2026\-12 (on d9481ba, pre\-removal HEAD).

&#x20;      Removed SubscriptionService::subscribe/createPayment, StripeWebhookController::fulfilSubscription,

&#x20;      config stripe *_subscription keys + their tests. PUT /api/user/subscription -> 403

&#x20;      'Plan changes are handled through JVZoo' (admin or not, Stripe never called). Subscription/

&#x20;      invoice/customer.subscription events apply no plan -> unfulfilled row + OPS alert + 200.

&#x20;      Top\-up checkout/webhook + JVZoo IPN untouched. DB columns kept (deprecated in docs).

&#x20;      Decision recorded in docs/DECISIONS.md + agent.md + README.md + this file + tag/commit messages.

\[x] t. Six hardening items + applySubscription cleanup: DONE.

&#x20;      1. (ff12e13) search-jobs:run orders active jobs by oldest updated\_at (+uuid), not

&#x20;         newest created\_at. Test: 3 active, limit 2 -> two oldest-updated picked.

&#x20;      2. (cc707dc) createOrReuse never reuses failed / timed\_out fingerprints; succeeded and

&#x20;         no\_results stay reusable. Tests updated + fresh-job test added.

&#x20;      3. (c728459) TopupController catches Stripe ApiErrorException -> 502 (no stack/secrets);

&#x20;         webhook dead-letters paid checkouts with no package/plan (reason missing\_metadata) and

&#x20;         incomplete-metadata path alerts OPS\_ALERT\_EMAIL (ids-only metadata asserted).

&#x20;      4. (cf1f3cd) processDiscovery: person-level lock, ONE open email\_scraper\_job per

&#x20;         (person,type) shared across users; a second user attaches their own hold; reconciler

&#x20;         captures/releases each hold. Tests: sequential two users + parallel two-process test.

&#x20;      5. (2e52bca) analytics reads filters.title (the key PeopleController stores), window starts

&#x20;         at subDays(days-1)->startOfDay(), buckets stay ordered. Test writes via /api/people/search.

&#x20;      6. (6d82c34) logout handles a Sanctum TransientToken (cookie/session auth). Tests: bearer

&#x20;         token revoked; transient token returns 200.

&#x20;      + (14492ea) SubscriptionService::applySubscription had NO callers -> class deleted.

&#x20;      Full PHP suite NOT re-run for t (per-item filters only).

\[x] v. Verification (no code changes): DONE.

&#x20;      PHP full suite (MySQL): 427 tests, 2582 assertions, OK, exit 0 (10:58), 1 pre-existing

&#x20;      PHPUnit deprecation. Python: 19 tests OK (1 skipped) + PSB\_TEST\_MYSQL=1 smoke 1 OK.

&#x20;      Scratch DB people\_search\_gui\_scratch (root-created, lalith granted): migrate:fresh --seed

&#x20;      exit 0 (plans + 7 top-up + 5 people seeded); artisan about exit 0; route:list exit 0 (41

&#x20;      routes). Git: branch audit/credit\-flow\-verification, no upstream, 61 ahead / 0 behind

&#x20;      origin/main, not on origin; tag archive/stripe\-subscriptions\-2026\-12 at d9481ba is on

&#x20;      origin; 10 commits after the tag unpushed; working tree clean.

\[x] w. Access, repo hygiene, test rename, seeder env: DONE.

&#x20;      1. (2ef4890) EmailScraperJobController: checkProgress + show allow the job owner OR a

&#x20;         user with a credit\_holds row (any status) holdable = the job. Test: A owner 200,

&#x20;         B shared-job holder 200, C no hold 404; B still 200 after hold released.

&#x20;      2. (dee4a2f) root scratch scripts (_\*.php x7, copy.bat, generate\_clean\_migrations.php)

&#x20;         removed from git; copies kept in M:\Projects\Laravel\PSA\PSA\_Updated\_Version\psb\_scratch\_scripts.

&#x20;      3. (c2ae4ff) KnownIssueReproTest -> CreditFlowRegressionTest; 4 stale test names fixed;

&#x20;         doc refs updated. Group tag still known\-issue.

&#x20;      4. (f1abbce) DatabaseSeeder runs PeopleSeeder only in local/testing; test asserts

&#x20;         production skips it while plans (3) + topup packages (7) still seed.

\[x] x. Raw-contact dead code removed: DONE.

&#x20;      Deleted PeopleController::checkEmailStatus / unifyResult / transformPerson / maskString (no

&#x20;      routes or callers). Rule kept: unrevealed email/phone is always null, never masked.

&#x20;      Tests (SearchLimitFeatureTest, 22 OK): no route/method returns raw email/phone; search,

&#x20;      show and my-contacts return null email/phone for an unrevealed user even when the DB holds

&#x20;      a value.



\## Known flags

\- Hold lease starts when the reconciler first sees `processing` (up to \~1 min late). Accepted.

\- Applying subscriptions via Stripe (applySubscription) lacks applySale guards. Leave until the

&#x20; direct-Stripe campaign.



\## Later (design work, after Task 2)

Atomic job claim + multiple workers + per-user/global in-flight caps + provider circuit breaker.

credits:health command and wallet-vs-ledger drift check. Alert when the oldest pending job is old.



\## Owner (user) actions pending

\- Prod: SELECT id,name,wallet,price,is\_active,payment\_gateway\_required,stripe\_price\_id FROM topup\_packages;

\- Rotate: JVZoo IPN secret, email\_scraper.py secrets, .env.testing DB password.



\## Working rules (keep context small)

\- One item per session. After an item is done, update this file, commit, and STOP.

\- Never print big output: redirect to a file, show head/tail/grep only.

\- Tests: use `php vendor/bin/phpunit --filter <Name> > .phpunit\_item.log` and print the last 15 lines.

&#x20; Run the full suite once, at the very end.

\- Never print a test file in full: use Select-String with context.

\- Do not open: vendor/, \_ide\_helper\*.php, local\_schema.json, backups/, composer.lock, storage/logs.

\- No production actions without the owner's explicit approval.

\- Do not use `git add -A` without checking `git status --short` first.


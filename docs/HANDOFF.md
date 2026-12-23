\# HANDOFF (read this first, then work ONE item at a time)



Repo: M:\\Projects\\Laravel\\PSA\\PSA\_Updated\_Version\\psb

Branch: audit/credit-flow-verification (unpushed; latest commit 343cccb)



\## Context

Dissemify (B2B lead-intelligence SaaS). Laravel 12 backend (psb), React SPA, Python scraper.

Launch via JVZoo around Dec 31 - Jan 2. An independent reviewer (Claude) verifies by running

code and diffs, and checks the evidence in your reports.



\## Settled decisions (do not reopen)

\- JVZoo is the only way to buy plans. Registration closed. No free plan.

\- Starter 463081: $3 / 7 days, then $15/month. Pro upsell 470785: $39/month (cancels Starter).

\- Enterprise $79 = future direct Stripe flow. Leave config commented out.

\- Top-ups stay on Stripe. Reveal and AI wallets are separate.

\- JVZIPN v1. Refund/chargeback/INSF suspend immediately. CANCEL-REBILL keeps access until expiry.

\- Reveal credits: hold -> capture | release. Direct reveal charges 1 credit at click.

\- Queued hold TTL 60 min; running lease 10 min (started\_at / updated\_at); late completion is logged.



\## Status

Task 1 (verify only): DONE. See docs/KNOWN\_ISSUES\_TASK1\_VERIFICATION.md and

tests/Feature/KnownIssueReproTest.php (group known-issue).



Task 2 (fixes), commits on this branch:

\[x] a. Reconciler: queued TTL vs running lease, completed\_after\_release log (343cccb)

\[x] b. bill(): $base computed from the row read under the lock (278d4e6)

\[x] c. suspended\_reason; BILL clears only INSF suspensions (332e09e)

\[x] d. withoutOverlapping(10) on both scheduled commands

\[x] e. releaseHold(): missing-user branch, no retry loop

\[x] f. person\_id JSON int vs string lookup test (e75a700)

\[x] g. AI generation: balance pre-check, reserve credit before provider call (e5acf32)

\[x] h. Repo hygiene: DONE. database/database.sqlite and backups/*.sql were already untracked + ignored (database/.gitignore, /backups/). Untracked via git rm --cached + added to .gitignore: _ide_helper.php, _ide_helper_models.php, local_schema.json, _l0_laravel_tests.txt, database/schema/mysql-schemaBack.zip, database/schema/mysql-schema.old.sql, tests/_dbdiag.php. Deleted the 0-byte stray `store($request`. Kept database/schema/mysql-schema.sql (Laravel schema dump, loaded by migrate).

\[ ] i. Still owed to the reviewer:

&#x20;      1. email\_scraper.py (Python discovery worker): how it claims a job (atomic?), what happens

&#x20;         if it dies mid-job, which email\_scraper\_jobs statuses it writes (does the reconciler's

&#x20;         timeout branch cover all of them?), throughput per worker per minute.

&#x20;      2. REAL parallel tests with two PHP processes (not sequential):

&#x20;         - 20 discovery requests with 1 reveal credit -> expect 1 hold, 1 job

&#x20;         - capture vs release race on the same hold

&#x20;      3. Small follow-up: wrap logCompletedAfterRelease() in try/catch (a cache failure must not

&#x20;         abort the reconcile command).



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


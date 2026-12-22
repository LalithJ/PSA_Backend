# Bug hunt + review request — `audit/post-merge-polish` → `main`

Repo: https://github.com/LalithJ/PSA_Backend
Branch: `audit/post-merge-polish` (6 commits ahead of `main` `2bf41eb`)
Compare: https://github.com/LalithJ/PSA_Backend/compare/main...audit/post-merge-polish
Author: agent007. Reviewer: you. **Review only — do not merge, do not push to `main`, do not run
migrations against anything but the test database.**

## Mission

Two things at once:

1. **Bug hunt** — try to break what this branch changed. Assume the fixes are wrong until you
   prove otherwise from the current code. We already had one review done from a stale snapshot
   and it wasted a cycle; re-read the files.
2. **Review** — is each fix correct, minimal, and consistent with the surrounding architecture
   (Laravel 12, MySQL, Sanctum, a separate Python provider service behind HTTP)?

A good outcome is a list of concrete defects with reproductions, not a summary of the diff.

## Environment

- PHP/Laravel 12, MySQL. Tests run against **`people_search_gui_test`** (forced by `phpunit.xml`;
  `tests/TestCase.php` throws if `APP_ENV != testing` or the DB name does not end in `_test`).
- Run: `php artisan test --compact` (full) or `php artisan test --filter=<TestClass>`.
  Baseline on this branch: **170 passed / 788 assertions, exit 0**.
- Tests build their own schemas by hand (`Schema::create(...)` in `setUp()`) and do **not** run
  migrations — so a schema mirror drifting from `database/migrations/` is itself a finding.
- No services are required: HTTP calls to the Python provider service are faked (`Http::fake`),
  storage is faked (`Storage::fake('local')`), Stripe is a duck-typed fake.
- Do **not** touch: `repomix-output.xml`, `audit_diff.txt`, `repomix-audit.xml` (untracked owner files).

## What changed (attack surface)

Full item map: `docs/AUDIT_POST_MERGE_POLISH.md` §3. Commits:

| Commit | Area |
| --- | --- |
| `a0007e9` | Stripe subscription absolute overrides (M-A), `api` rate limiter + `throttle:api` (M-B), export 500/cleanup/`max:5000`, `SearchJobRunner` attempt close-out on provider 404, `PeopleController` redundant `load('plan')`, webhook `Log::warning` |
| `4133fc4` | N1 empty reveal values, N5 LIKE escaping, N6 search-reuse message + owner subscriber |
| `0396836` | N3 analytics JSON-null/empty positions in SQL, N4 dedicated credits exception + generic AI error |
| `cbaf259` | N7 export shape validation + `stringify()`, N8 `avatar_url` `url:http,https`, N9 strict wallet `match()` |
| `e0e41ab` | N10 int casts, N11 latest attempt by `sequence`, N12 duplicate-reveal shape, N13 `limit(500)`, N14 dead relation, N15 note |
| `3c44e85` | N2 `users.subscription_plan_id` CASCADE → RESTRICT (migration + tests + prod SQL) |

## Where to dig (hypotheses worth testing)

**Money / credits (highest impact)**
- N1: `ContactRevealController::hasContactValue()` — what other "empty" encodings exist in
  `people.email` / `people.phone` (e.g. `[""]`, `[" "]`, `null` inside an array, `0`, `'N/A'`)?
  Does a reveal of a person with a JSON array of several emails still behave the same? Can a
  person now enter discovery twice / create duplicate `EmailScraperJob`s? Is the duplicate-reveal
  branch reachable without a charge?
- N9: `match()` now throws `InvalidArgumentException` inside `DB::transaction`. What does the
  caller (`TopupController::purchase`, Stripe webhook `fulfilTopUp`) do with that exception —
  does a bad package row now 500 the webhook and cause Stripe retries? Is that better than the
  old silent credit?
- M-A: does any other code path read `stripe.success_url_absolute` for subscriptions?
- N4: is `InsufficientAiGenCreditsException` caught anywhere that used to catch a plain
  `RuntimeException` and now misses? Does the 422 body change break any client contract?

**Search / provider flow (must not regress)**
- N5: `performLocalPersonSearch()` — do escaped LIKE terms still match the same real names
  (apostrophes, `%`/`_` in real names, multi-word names, Unicode)? Does `ESCAPE '!'` behave the
  same on MySQL 8 and MariaDB? Any path still interpolating user input into `LIKE`?
- N6: `SearchJobService::createOrReuse()` — with the owner-subscribe skip, does `GET
  /api/search-jobs` (index), `show()`, and the React poll still see the job for the owner and for
  a second user? Is the insert-race branch consistent? Does `reused` + new `status` change
  anything downstream?
- `SearchJobRunner` (M-polish): attempt close-out on `ProviderJobNotFoundException` — any path
  where `finalizeFailure()` is called for a job whose *latest* attempt belongs to another
  provider/sequence?
- Confirm **nothing** in these commits changes `PythonProviderServiceClient`, the provider
  contract, or the `start()` path.

**Data integrity**
- N2: is `restrictOnDelete()` correct for every FK direction (users→plans)? What happens on
  `SubscriptionPlan::find()->delete()`, on `php artisan migrate:fresh`, on the schema-dump
  install path (`database/schema/mysql-schema.sql` still shows CASCADE)? Does `down()` really
  restore CASCADE? Any code that deletes plans (seeders, admin UI, tests)?
- N7: can a crafted export payload still reach `implode()` / `htmlspecialchars()` with a
  non-string? What about `options.*` now being `boolean` — does the SPA send anything else?
- N3: the `whereRaw` is MySQL-specific — is `filters` guaranteed to be valid JSON (any legacy
  rows that would make `JSON_EXTRACT` error)? Does the PHP backstop filter still make sense?
- N13: `limit(500)` — does any client rely on getting *all* rows?

**Security / abuse**
- M-B: is 60/min per user right for the SPA poll (every ~3s = 20/min per tab — what about
  several tabs)? Does the limiter key on `user()->id` work with Sanctum bearer tokens and with
  the `EnsureFrontendRequestsAreStateful` middleware in `bootstrap/app.php`? Is `throttle:api`
  applied to every authenticated route, and is anything now double-throttled?
- N8: is `url:http,https` sufficient, or does it still allow `http://` for avatars (mixed
  content)? Any stored avatar values that would now fail validation?
- N12: does adding `status`/`message` to the duplicate-reveal response break the SPA
  (`people-search-vite/src/services/database.ts` reads `response.data.value`)?

## Ground rules

- Verify against the **current files**; cite `path:line`. Label each claim
  VERIFIED / LIKELY / ASSUMED.
- Prefer a runnable reproduction (a failing test or a `php artisan test --filter=...` command)
  over prose. If you add a test, keep it on a scratch branch — do not push to this branch.
- Classify each finding: **confirmed bug / design risk / nitpick / already-known** (known items
  are listed below — don't re-report them).
- For each finding: severity, file:line, root cause, reproduction, expected vs actual, suggested
  minimal fix, and whether it touches the Laravel↔Python provider boundary.
- **No refactors.** We want defects, not style opinions, unless a style issue causes a bug.

## Already known — do not re-report

- M3: `User::$appends` runs 2 `COUNT(*)` per serialization (deferred).
- C1: `stripe_processed_events` claims have no lease/expiry; a crash between claim and
  fulfilment leaves the event permanently "duplicate" (manual runbook in
  `docs/AUDIT_STAGE_1_PREMERGE.md` §4).
- `people-search-vite/src/components/Search.tsx`: 4 pre-existing `TS2367` errors block
  `npm run build` (`vite build` works). SPA has no git history.
- `database/schema/mysql-schema.sql` still shows the old CASCADE FK for
  `users.subscription_plan_id` (regenerate after the prod SQL lands).
- No live end-to-end smoke test (Vite → Laravel → Python) has been run yet.
- Export download is now authenticated: backend and rebuilt SPA must deploy together.

## Deployment context (for judging severity)

Prod SQL (run before deploy): `stripe_processed_events`, `export_requests.file_path`,
`migrations` rows — `docs/AUDIT_STAGE_1_PREMERGE.md` §1; N2 FK change —
`docs/AUDIT_POST_MERGE_POLISH.md` §1. Rollback SQL is in both docs.

# Audit — post-merge polish (branch `audit/post-merge-polish`) — agent007

Companion to `docs/AUDIT_REMEDIATION_STAGE_1..3.md` and `docs/AUDIT_STAGE_1_PREMERGE.md`.
Covers the re-audit items **M-A, M-B** and **N1–N15** (all confirmed against the code).

## 1. N2 — production SQL (`users.subscription_plan_id`: CASCADE → RESTRICT)

`users.subscription_plan_id` was `ON DELETE CASCADE`: deleting a row from
`subscription_plans` silently deleted every user on that plan and, through their own
cascades, their `search_history`, `credit_transactions`, `my_contacts`,
`revealed_contacts`, `generated_messages`, `export_requests`, `search_jobs`,
`email_scraper_jobs`, `contact_discovery_jobs`, `scraper_job_subscribers`,
`search_job_subscribers` and `user_profiles`.

Migration: `database/migrations/2026_12_21_000003_restrict_subscription_plan_delete.php`.

Manual operator SQL (run BEFORE deploy, or let `php artisan migrate --force` do it):

```sql
ALTER TABLE `users`
  DROP FOREIGN KEY `users_subscription_plan_id_foreign`,
  ADD CONSTRAINT `users_subscription_plan_id_foreign`
    FOREIGN KEY (`subscription_plan_id`) REFERENCES `subscription_plans` (`id`)
    ON DELETE RESTRICT ON UPDATE NO ACTION;

SET @b := (SELECT IFNULL(MAX(`batch`), 0) + 1 FROM `migrations`);
INSERT INTO `migrations` (`migration`, `batch`) VALUES
  ('2026_12_21_000003_restrict_subscription_plan_delete', @b);
```

Verify:

```sql
SELECT CONSTRAINT_NAME, DELETE_RULE
  FROM information_schema.REFERENTIAL_CONSTRAINTS
 WHERE CONSTRAINT_SCHEMA = DATABASE()
   AND CONSTRAINT_NAME = 'users_subscription_plan_id_foreign';
-- expect DELETE_RULE = RESTRICT
```

Behaviour after the change: `DELETE FROM subscription_plans WHERE id = …` fails with
`Cannot delete or update a parent row: a foreign key constraint fails` while any user is
still on that plan. Reassign those users first (`UPDATE users SET subscription_plan_id = …`).
Deleting a plan with **no** users still works.

### Rollback

```sql
ALTER TABLE `users`
  DROP FOREIGN KEY `users_subscription_plan_id_foreign`,
  ADD CONSTRAINT `users_subscription_plan_id_foreign`
    FOREIGN KEY (`subscription_plan_id`) REFERENCES `subscription_plans` (`id`)
    ON DELETE CASCADE ON UPDATE NO ACTION;

DELETE FROM `migrations`
 WHERE `migration` = '2026_12_21_000003_restrict_subscription_plan_delete';
```

Rollback note: restoring `CASCADE` re-exposes the mass-deletion hazard — only roll back
together with an application change that never deletes plans.

Note: `database/schema/mysql-schema.sql` still shows the old `ON DELETE CASCADE`
constraint (intentionally not regenerated here). The migration re-applies the fix on
`schema:dump`-based installs; regenerate the dump after the production SQL is in.

## 2. Pre-deploy data check (N9)

`wallet` is a plain `varchar` (default `reveal`), and `TopUpService::applyTopUp()` /
`TopupPackage::transactionType()` now throw `InvalidArgumentException` on anything other
than `reveal` / `ai_gen`. Confirm production has no legacy values:

```sql
SELECT DISTINCT `wallet` FROM `topup_packages`;
-- expect only: reveal, ai_gen
```

## 3. Item map (commit → fixes)

| Commit | Items |
| --- | --- |
| `a0007e9` | M-A (subscription Stripe absolute overrides), M-B (`api` rate limiter in `AppServiceProvider`, `throttle:api`), export max/generic-500/cleanup, runner attempt close-out on 404, redundant `load('plan')`, webhook `Log::warning` |
| `4133fc4` | N1 empty reveal values → discovery; N5 LIKE escaping + `preg_split`; N6 reuse message + no owner subscriber row |
| `0396836` | N3 analytics JSON-null/empty positions filtered in SQL; N4 `InsufficientAiGenCreditsException` + generic provider error |
| `cbaf259` | N7 export shape validation + `stringify()` flattening; N8 `avatar_url` `url:http,https`; N9 strict wallet `match()` |
| `e0e41ab` | N10 int casts; N11 latest attempt by `sequence`; N12 duplicate-reveal shape; N13 `limit(500)` lists; N14 dead `Person::connections()`; N15 `DEEPSEEK_THINKING` note |
| `fix(audit N2)` (this commit) | N2 forward migration + `SubscriptionPlanDeleteGuardTest` |

Laravel ↔ Python provider flow is untouched: no change to `PythonProviderServiceClient`,
`SearchJobRunner` provider calls, or the provider contract. N6 changes only the
`subscribe()` call / response message.

## 4. Review follow-ups (F1–F8)

Independent bug-hunt review at `fda56c7`. Verdicts and actions:

| # | Verdict | Action |
| --- | --- | --- |
| F1 | **Confirmed (High)** — `preg_split('/…/u', …)` returns `false` on invalid UTF-8 → `foreach` over `false` → 500 on `/api/people/search` (reproduced: `POST name="\xFF\xFE"` → 500 at `PeopleController.php:156`). | **Fixed**: dropped the `/u` modifier in both `preg_split()` calls (ASCII whitespace/`,;` splitting needs no Unicode mode). Regression test `SearchLimitFeatureTest::test_invalid_utf8_search_input_does_not_500` (fails before the fix with 500). |
| F2 | **Confirmed (Low, regression from N1)** — `'0'` phone was `empty()` before and went to discovery; the new gate charged a credit. | **Fixed**: `'0'` added to the phone sentinel list in `hasContactValue()`. Email `'0'` was already empty (`array_filter` drops `'0'`). Tests: data-provider `'0'` email case + `test_zero_phone_placeholder_enters_discovery_without_charging`. |
| F3 | **Confirmed (Low)** — `TopupController::purchase()` caught only `RuntimeException`; the new `InvalidArgumentException` (unknown wallet) escaped → 500 instead of 422. | **Fixed**: explicit `catch (\InvalidArgumentException)` → `report()` + 422 `'This top-up package is not available.'`. Test: `TopUpFeatureTest::test_purchase_unknown_wallet_package_returns_422_not_500` (failed with 500 before). Webhook path unchanged (it catches `Throwable` → releases claim → 500 → Stripe retries, as intended). |
| F4 | **Confirmed design risk** — 60/min per-user bucket shared with the ~20/min SPA poll: 3+ tabs saturate it. | **Fixed (F4a)**: `api` stays 60/min; poll paths (`api/search-jobs/*`, `api/emailscraper/jobs/*`) return `Limit::none()` from the `api` limiter and use the `poll` limiter at 150/min per user (keyed by user id). Tests: bucket separation, per-user isolation. **F4b (shared 3s provider-status cache) skipped** — with a 3s poll and 3s TTL it saves little for one tab and adds up to 3s completion latency; revisit after the campaign. NOTE: F4a does not reduce provider load. |
| F5 | **Confirmed (Low, latent)** — `referenceAndAttempt()` polled the oldest attempt while controllers used the newest. | **Fixed**: `attempts()->reorder('sequence','desc')->first()` in `referenceAndAttempt()` and `finalizeFailure()`. Note: `orderByDesc('sequence')` alone is NOT enough because the relation already applies `orderBy('sequence')` ASC. Test: `test_runner_uses_the_latest_attempt_by_sequence`. |
| F6 | **Confirmed design risk (deliberate)** — paid webhook with a missing package/plan row: 200 + `Log::warning`, no Stripe retry. | Deferred (ops-visible dead-letter / `report()` — next time this area is touched). |
| F7 | **Confirmed (Nitpick)** — `GET /api/exports` was unbounded while N13 lists got `limit(500)`. | **Fixed**: `limit(500)` + `test_index_is_capped_at_500_rows`. |
| F8 | **Deployment note** — if prod sets `STRIPE_SUCCESS_URL_ABSOLUTE` and relied on it for subscriptions, subscription checkout now uses the `*_SUBSCRIPTION` keys (or `FRONTEND_URL` + `/plans`). | Documented; set `STRIPE_SUCCESS_URL_ABSOLUTE_SUBSCRIPTION` / `STRIPE_CANCEL_URL_ABSOLUTE_SUBSCRIPTION` in prod if needed. |

Reviewer note that did **not** hold: `SearchJobService::normalizeSearchFilter()` has no `/u`
modifier (`preg_replace('/\s+/', ' ', trim($value))`, line 192) — no change needed there.

Test-schema drift (hand-built `users` tables without the plans FK) left as-is; N2 is covered by
`SubscriptionPlanDeleteGuardTest`.

## 5. Open decisions after review

- **F4 rate limit**: decided — F4a shipped (split buckets, 150/min poll). F4b (provider-status
  cache) deferred until after the campaign; a provider load test (psascraper `status()` p95,
  concurrency ceiling, Laravel p95, MySQL/Python bottleneck) should come first.
- **F6**: approved in principle — `stripe_unfulfilled_events` + `stripe:unfulfilled` list/replay,
  200 only after the dead-letter row commits (else release the claim + 500), alert mail after
  commit in try/catch, replay idempotent via ledger check + `lockForUpdate()`, dry-run unless
  `--confirm`. Waiting on owner: alert address, prod mailer confirmation, campaign date, Stripe
  test keys.
- SPA 5s poll + `Retry-After` backoff: deferred until after the campaign (needs an SPA deploy).

## 6. Deferred

- M3 (`User::$appends` runs 2 `COUNT(*)` per serialization).
- C1 webhook-claim lease/expiry (see `AUDIT_STAGE_1_PREMERGE.md` §4).
- `people-search-vite` `Search.tsx` `TS2367` (blocks `npm run build`, not `vite build`);
  SPA has no git history (backup under `M:\Projects\React\_backups\people-search-vite-2026-12-21\`).
- Live end-to-end smoke test (Vite → Laravel → Python) still not run.

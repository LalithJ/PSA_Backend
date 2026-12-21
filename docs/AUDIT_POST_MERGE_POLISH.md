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

## 4. Deferred

- M3 (`User::$appends` runs 2 `COUNT(*)` per serialization).
- C1 webhook-claim lease/expiry (see `AUDIT_STAGE_1_PREMERGE.md` §4).
- `people-search-vite` `Search.tsx` `TS2367` (blocks `npm run build`, not `vite build`);
  SPA has no git history (backup under `M:\Projects\React\_backups\people-search-vite-2026-12-21\`).
- Live end-to-end smoke test (Vite → Laravel → Python) still not run.

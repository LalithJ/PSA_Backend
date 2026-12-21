# JVZoo launch prep — blockers, plan catalog, expiry, SPA impact — agent007, 2026-12-21

Branch `audit/post-merge-polish`. No production actions taken.

## 1. Blockers (implemented, behind flags)

| Change | Where | Flag / behaviour |
| --- | --- | --- |
| Public self-registration closed | `AuthController::register()` | `config('auth.registration_enabled')` ← `REGISTRATION_ENABLED` (default **false**). Closed → `403 {"code":"registration_closed"}`. Local `.env` has `REGISTRATION_ENABLED=true`; production leaves it unset/false. |
| Free plan changes blocked | `UserController::updateSubscription()` | Non-admins → `403 {"code":"plan_change_not_allowed"}`. Admins = e-mails in `ADMIN_EMAILS` (comma list, `User::isAdmin()`); there is no role column, so this is env-driven. |
| No free plan | — | Catalog is Starter / Pro / Enterprise only; `free` already rejected by validation. |

**Deploy note:** production must have `REGISTRATION_ENABLED=false` (or unset) and `ADMIN_EMAILS` set to
the support/admin addresses that may still switch plans. The IPN (JVZoo) becomes the only way to
create an account or change a plan.

## 2. Plan catalog (implemented: seeder + migration `2026_12_21_000004_update_plan_prices_and_ai_credits`)

| Plan | Reveal | AI gen | Search/mo | Max/query | Price | Annual |
| --- | --- | --- | --- | --- | --- | --- |
| Starter | 300 | **300** (was 100) | 1,000 | 30 | **$9** (was $19) | **0** (was $190) |
| Pro | 1,000 | **1,000** (was 300) | 10,000 | 50 | **$39** (was $49) | **0** (was $490) |
| Enterprise | 5,000 | 1,000 | 50,000 | 70 | **$79** (was $99) | **0** (was $990) |

The $3 / 7-day Starter trial is a JVZoo product setting, not a plan column. The migration is
idempotent (update by slug) and reversible (`down()` restores the old values).

Manual SQL (if not using `php artisan migrate --force`):

```sql
UPDATE `subscription_plans` SET `ai_gen_limit` = 300, `price` = 9.00,  `annual_price` = 0.00 WHERE `slug` = 'starter';
UPDATE `subscription_plans` SET `ai_gen_limit` = 1000, `price` = 39.00, `annual_price` = 0.00 WHERE `slug` = 'pro';
UPDATE `subscription_plans` SET `price` = 79.00, `annual_price` = 0.00 WHERE `slug` = 'enterprise';

SET @b := (SELECT IFNULL(MAX(`batch`), 0) + 1 FROM `migrations`);
INSERT INTO `migrations` (`migration`, `batch`) VALUES
  ('2026_12_21_000004_update_plan_prices_and_ai_credits', @b);
```

Note: existing users keep their stored `reveal_monthly_credits` / `ai_gen_monthly_credits`
until their next renewal (IPN `BILL` resets them).

## 3. Expiry enforcement — report (unchanged by this commit)

- `subscription_expires_at` is **written only** by `SubscriptionService::applySubscription()`
  (`now()->addMonth()`); `register()` never sets it.
- It is **read nowhere** — no middleware (there is no `app/Http/Middleware` directory), no gate
  in search / reveal / export / message-generation / credits. An expired subscription keeps
  full access today.
- Quotas are plan-derived (`remaining_searches` counts `search_history` vs the plan row); credit
  balances are stored columns — so expiry must be enforced explicitly.
- **Decision: NULL expiry = no expiry (option a)** for now. The IPN handler must always set an
  expiry (test required).
- Production count of accounts without an expiry:

```sql
SELECT COUNT(*) AS users_with_null_expiry FROM `users` WHERE `subscription_expires_at` IS NULL;

-- optional breakdown
SELECT p.`slug`, COUNT(*) AS users
  FROM `users` u JOIN `subscription_plans` p ON p.`id` = u.`subscription_plan_id`
 WHERE u.`subscription_expires_at` IS NULL
 GROUP BY p.`slug`;
```

- Enforcement shape (not implemented): middleware on the `auth:sanctum` group returning
  `403 {"code":"subscription_expired"}` when `subscription_expires_at` is past; NULL passes.
  `CANCEL-REBILL` leaves expiry alone; `RFND` / `CGBK` / eCheck chargeback set it to `now()`.

## 4. SPA changes this scope needs (`people-search-vite`, no git — back up before editing)

1. **Hide/disable registration** — the sign-up page calls `/api/register` (`apiAdapter.signUp`);
   with the flag off it will get `403 registration_closed`. Hide the entry points and show
   "accounts are created at purchase".
2. **Hide/disable plan-change UI** — the plan cards / "switch plan" action call
   `PUT /api/user/subscription` → `403 plan_change_not_allowed`. Replace with a
   "manage your plan at the store" message.
3. **Price display** — `SubscriptionPlans.tsx` renders "Annual billing available ($X/yr)" when
   `priceAnnual` > 0; zeroing `annual_price` hides it automatically, but the monthly price text
   must show the new $9 / $39 / $79 and the Starter trial ($3 for 7 days, then $9/mo).
4. **Set-password page** — new route (e.g. `/set-password?token=…`) calling a new API endpoint
   for the e-mailed link the IPN sends to new buyers.
5. **Reactivate / suspended screen** — when the backend returns `subscription_expired` (or a
   suspended state), show a renew screen instead of a generic error.
6. **JVZoo purchase buttons** — link the plan CTA to the JVZoo product URLs (config-driven, like
   the sale site's `buyUrls`).

## 5. Secret handling

`JVZOO_IPN_SECRET` lives in the local `.env` only (gitignored); `.env.example` carries an empty
placeholder. Grep of the working tree and **all** git history (`git log --all -S <value>`) found
the secret in **no commit** — nothing to purge. The value was pasted into chat, so rotate it in
the JVZoo dashboard before launch and update `.env` + production `.env`.

# Top-Up Packages Runbook — v1.0 — agent007

**Date:** 2026-12-23
**Scope:** the final top-up catalog (item n), Stripe one-time price ids, env names,
deploy-time seeding. Supersedes the old six packages (reveal 10/50/200,
ai_gen 50/200/500) everywhere.

## Final catalog (7 packages)

| Wallet | Credits | Price (USD) | Name | Env var (Stripe price id) |
|---|---:|---:|---|---|
| reveal | 50 | 5.00 | Reveal Credits — 50 | `STRIPE_TOPUP_PRICE_REVEAL_50` |
| reveal | 100 | 9.00 | Reveal Credits — 100 | `STRIPE_TOPUP_PRICE_REVEAL_100` |
| reveal | 300 | 25.00 | Reveal Credits — 300 | `STRIPE_TOPUP_PRICE_REVEAL_300` |
| reveal | 1000 | 75.00 | Reveal Credits — 1000 | `STRIPE_TOPUP_PRICE_REVEAL_1000` |
| ai_gen | 200 | 5.00 | AI Gen Credits — 200 | `STRIPE_TOPUP_PRICE_AI_GEN_200` |
| ai_gen | 600 | 7.00 | AI Gen Credits — 600 | `STRIPE_TOPUP_PRICE_AI_GEN_600` |
| ai_gen | 2000 | 16.00 | AI Gen Credits — 2000 | `STRIPE_TOPUP_PRICE_AI_GEN_2000` |

Rules enforced by `database/seeders/TopupPackageSeeder.php`:

- every package is `payment_gateway_required = true` (no direct-add for catalog packages);
- `stripe_price_id` comes from `config('topup.prices')` (the env vars above); blank by default;
- `is_active = true` **only** when the price id is non-empty, otherwise `false`;
- idempotent, keyed on `(wallet, credits)` — `reveal:50` and `ai_gen:200` already exist
  from the old catalog and are updated in place (price/name/gateway flag), no duplicates;
- an existing non-empty `stripe_price_id` is **never** overwritten with a blank value;
- rows not in the catalog (the old six) are set `is_active = false` and **kept** — credit
  history (`credit_transactions.reference_id`) still references them.
- the one-time migration `2026_12_23_000002_delete_retired_topup_packages` then **deletes**
  the four retired rows — `(reveal, 10)`, `(reveal, 200)`, `(ai_gen, 50)`, `(ai_gen, 500)` —
  only when `is_active = 0` (an accidentally re-activated row is left for manual review).
  The seven final packages are never touched; re-running the migration is a no-op.

## Creating the Stripe one-time prices

Do **test mode first**, then repeat the same steps in **live mode**.

### Test mode

1. Stripe Dashboard → **Test mode** ON → **Products** → **+ Add product**.
2. For each of the 7 rows above:
   - **Name:** exactly the catalog name (e.g. `Reveal Credits — 50`).
   - **Pricing:** **One-time** → amount = the catalog price (e.g. `$5.00`), currency USD.
   - Save, open the price, copy the `price_...` id (the **one-time** price id, not the
     product id).
3. Put the 7 ids in the server `.env` (see below) and run the seeder. Verify in the app
   that the Credits page lists the 7 packages and a test purchase opens Stripe Checkout.
4. Complete a test purchase with the Stripe test card `4242 4242 4242 4242`; confirm the
   webhook credits the wallet (see `docs/STRIPE_SETUP.md` for webhook setup).

### Live mode

1. Switch the Dashboard to **Live mode** and repeat step 2 for all 7 products.
   Live price ids are different from test ids.
2. Replace the 7 env values on the server with the live ids, clear config cache and re-run
   the seeder (it updates the stored ids in place).

> Note: because the seeder never blanks an existing price id, changing an env var to empty
> does **not** deactivate a package that already has an id stored. To deactivate a package,
> clear its `stripe_price_id` in the DB (`UPDATE topup_packages SET stripe_price_id = NULL,
> is_active = 0 WHERE wallet = '...' AND credits = ...;`) and re-run the seeder.

## Server `.env` names

```
STRIPE_TOPUP_PRICE_REVEAL_50=
STRIPE_TOPUP_PRICE_REVEAL_100=
STRIPE_TOPUP_PRICE_REVEAL_300=
STRIPE_TOPUP_PRICE_REVEAL_1000=
STRIPE_TOPUP_PRICE_AI_GEN_200=
STRIPE_TOPUP_PRICE_AI_GEN_600=
STRIPE_TOPUP_PRICE_AI_GEN_2000=
```

Also required for Checkout: `STRIPE_KEY`, `STRIPE_SECRET`, `STRIPE_WEBHOOK_SECRET`,
`FRONTEND_URL`, `STRIPE_SUCCESS_URL` / `STRIPE_CANCEL_URL` (see `docs/STRIPE_SETUP.md`).

## Deploy-time seeder step

After the code is deployed and the `.env` is updated:

```bash
php artisan config:clear
php artisan migrate --force          # runs 2026_12_23_000002 (deletes the 4 retired rows, inactive only)
php artisan db:seed --class=TopupPackageSeeder --force
```

Verify:

```sql
SELECT id, name, wallet, credits, price, payment_gateway_required, stripe_price_id, is_active
FROM topup_packages
ORDER BY wallet, credits;
```

Expected: 7 catalog rows with `payment_gateway_required = 1`; those with an env price id
have `is_active = 1` and the `price_...` id; the four retired rows (reveal 10/200, ai_gen
50/500) are gone once the `2026_12_23_000002` migration has run (`php artisan migrate --force`
— it runs automatically on deploy).

Re-running the seeder is safe: it never duplicates rows and never blanks a stored price id.

## Notes

- `TopUpService::purchase()` refuses a `payment_gateway_required = false` package unless the
  caller is an admin (`ADMIN_EMAILS`) or `topup.allow_direct_add` is true (default false).
- A package that is active but has no Stripe price id returns
  "Payment is not configured for this package." and adds no credits.
- Tests: `tests/Feature/TopupPackageSeederTest.php` (seeding/activation/idempotency/old rows)
  and `tests/Feature/TopUpFeatureTest.php` (purchase paths).

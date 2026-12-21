# JVZoo IPN facts — reference for the onboarding handler — agent007, 2026-12-21

Companion to `docs/JVZOO_ONBOARDING_AND_F6_SCOPE.md`. **Nothing here is verified against a
JVZoo vendor account** — the facts below come from JVZoo help pages as provided by the owner
(sources: jvzoo.tawk.help, jvzoo.zendesk.com, support.jvzoo.com). Before implementing, pull
the IPN spec from **our own vendor account** (v1 vs v2 field names differ).

## 1. Product / funnel mechanics

- **Auto-Cancel**: JVZoo can automatically cancel a customer's existing subscription when they
  buy an upsell or alternate version (their example: a trial funnel where the upsell replaces
  the monthly rebill). Set on the upsell product: Seller's Dashboard → edit product →
  **Advanced** tab → pick the product to cancel. On our Pro product this would point at the
  Starter trial.
- **One-click upsell**: with the funnel's One Click Upsell turned on the buyer adds the upsell
  without re-entering payment details. Requires every product to be approved by JVZoo
  compliance and the funnel's own buy buttons to be used.
- **Trials**: a trial is set up under the product's **Price** tab as a Subscription/Recurring
  payment with trial days + recurring price; the trial price field is the same one used for a
  $0.00 free trial (our $3 trial uses that field — confirm in the product editor).
- **Upsell linking**: upsell IPNs include the **parent receipt number**, which lets the
  handler tie the Pro purchase to the Starter purchase.

## 2. IPN transaction types (map to plan logic)

`SALE` (first purchase) · `BILL` (rebill) · `RFND` (refund) · `CGBK` (chargeback) · `INSF`
(insufficient funds) · `CANCEL-REBILL` · `UNCANCEL-REBILL`.

- A refunded recurring product also produces a `CANCEL-REBILL`.
- **Field names differ between IPN versions**: there is an older IPN and a newer **v2** IPN.
  In v2 the rebill receipt id gets a suffix such as `-B001`, and amounts are in dollars. Give
  the implementer the docs from our own vendor account, not generic examples — an online
  example was found using yet another set of field names.

## 3. Handler rules that follow from this

1. **Auto-Cancel will probably send a `CANCEL-REBILL` for Starter** (not confirmed in the
   docs). The Starter cancel may arrive **before or after** the Pro `SALE`. Therefore:
   **suspend/downgrade a user only if the cancelled product is the plan they currently hold**
   — a Starter cancel must never suspend a Pro user.
2. **Cancel is not refund.** `CANCEL-REBILL` = access continues until the paid period ends
   (leave `subscription_expires_at` alone). `RFND` / `CGBK` = suspend/downgrade immediately.
3. **Failed rebills**: JVZoo retries a failed payment three more times over seven days. Per
   product you choose whether repeated failures freeze or cancel the subscription; cancel
   sends a cancellation IPN. **Choose Cancel** on our recurring products so the handler gets
   a signal. Either way, the app's own expiry check (`subscription_expires_at`) stays as the
   backstop.
4. **Upsell**: use the parent receipt number to link the upsell to the original purchase, so
   one user/plan change is not treated as two unrelated sales.

## 4. Research findings (2026-12-21, agent007)

Verified from public sources (JVZoo's own help pages are Cloudflare-blocked from here):

- **cverify algorithm — CONFIRMED by two independent implementations** (gist `OffS3c/fd9d95eb…`
  which cites the official JVZoo article `jvzoo.zendesk.com/hc/en-us/articles/206456857`, and
  the PHP reference gist `bryanmc/5528327`):
  1. take every POST field except `cverify`;
  2. sort the field **names** alphabetically;
  3. concatenate each value followed by `|` (`v1|v2|…|`);
  4. append the secret key (the JVZIPN secret from the seller account);
  5. `sha1` of the UTF-8 string, take the **first 8 hex characters, uppercased**;
  6. compare with `cverify` (constant-time compare).
  No JVZoo API lookup is involved — the earlier API-lookup idea was wrong.
- **v1 field names** (from the reference mock request): `ccustname`, `ccuststate`, `ccustcc`,
  `ccustemail`, `cproditem`, `cprodtitle`, `cprodtype`, `ctransaction`, `ctransaffiliate`,
  `ctransamount`, `ctranspaymentmethod`, `ctransvendor`, `ctransreceipt`, `cupsellreceipt`,
  `caffitid`, `cvendthru`, `ctranstime`, `cverify`. **`ctransaction` is the transaction TYPE**
  (`SALE`, `RFND`, …) in v1 — not an id — so the idempotency key must combine
  `ctransreceipt` + `ctransaction` + `ctranstime`.
- **JVZIPN v2 exists** (JVZoo blog, Nov 2025): explicit field names (`customer_email`,
  `product_id`, `transaction_type`, `status`, `transactionPayouts`), “signature verification
  model remains unchanged”, and **v1 is supported indefinitely**. v2 docs live on
  `jvzoosupport.com` (blocked from here). Decide v1 vs v2 from what the seller dashboard
  actually offers under External Program Integration.
- **Not verifiable from here** (official article blocked): the v1 resend policy (“hourly for
  72 h”), whether `ctransamount` is in pennies or dollars, and the full event-type list
  (`SALE`, `BILL`, `RFND`, `CGBK`, `INSF`, `CANCEL-REBILL`, `UNCANCEL-REBILL` — third-party
  summaries only). Confirm with the dashboard's test IPN before coding the mapping.

## 5. Still to confirm from the vendor account / product editor

- Exact IPN version (v1 vs v2) and the real field names + signature/verification method.
- Whether Auto-Cancel actually emits `CANCEL-REBILL` for the Starter trial, and its ordering
  relative to the Pro `SALE`.
- Trial field name and the $3 trial configuration on the Starter product.
- Recurring failure handling set to "Cancel" on every recurring product.
- Refund/chargeback business rule (downgrade immediately vs at period end; claw back top-ups?).

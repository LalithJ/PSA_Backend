Repo: Dev > Windows(Laragon) - M:\Projects\Laravel\PSA\PSA_Updated_Version\psb
Repo: Production> Ubuntu(Apache2,Mysql,php) - /var/www/html/peoplesearchapp/backend/

# Dissemify — People-Search Backend (Laravel)

The Laravel (`people_search_gui`) backend for the Dissemify B2B people-search SaaS.
Authenticated users search for B2B contacts. Searches hit a shared `people` table
first; when no local results exist, a background scraper job (an external Python
worker, see the `psascraper` repo) discovers and enriches LinkedIn profiles and
promotes them into the shared `people` pool, after which the search returns local
results. The app is Stripe-ready for billing, with two independent credit wallets
and DB-driven plans.

> **Authoritative spec:** `agent.md` in this repo is the source of truth for the
> implemented features (AI message generation, credits, plans, My Contacts, search
> entitlements, scraper-job dedup). Treat it as the canonical reference; this README
> is an operational overview and index.

> **Billing:** Stripe = top-ups only. Main plans = JVZoo only. Do not re-add Stripe subscriptions. See `docs/DECISIONS.md`.

---

## Stack

| Component | Version / detail |
|---|---|
| PHP | `^8.2` (developed on 8.3.x under Laragon) |
| Framework | `laravel/framework` `^12.0` |
| Auth (API) | `laravel/sanctum` `^4.2` — bearer tokens |
| Billing | `laravel/cashier` `^16.5` — Stripe Checkout + webhook (placeholder keys) |
| Database | MySQL (`people_search_gui`; Laragon `127.0.0.1:3306`) |
| Frontend | React + Vite app served under `/psa_app/` (separate repo) |
| Scraper worker | External Python worker (`psascraper`) that consumes `scraper_jobs` |

> Note: `BACKEND_SETUP.md` is a legacy quick-start and still shows PostgreSQL; the
> current project uses **MySQL**. See **Getting started** below for the accurate path.

---

## Architecture overview

```
React (psa_app)  ──HTTP──▶  Laravel /api  ──▶  MySQL people_search_gui
                                  │
                                  │ creates scraper_jobs
                                  ▼
                         Python worker (psascraper)
                         Serper discovery -> Bright Data enrichment
                         -> promote into people/experience/...
                         -> complete/fail the job
```

- **`people`** is a single **shared pool** of enriched profiles across all users.
  Per-user privacy is enforced only at the **reveal** layer (`revealed_contacts` /
  `my_contacts`) — email/phone are gated per `person_id` + user, never by isolating
  `people` rows per user.
- **Laravel and the worker are decoupled.** Laravel writes durable `scraper_jobs` /
  `leads` rows; the worker owns job completion/failure and promotion.

### Two independent consumption systems (do not conflate)

1. **Search allowance** (tracked, not a wallet):
   - `subscription_plans.monthly_search_limit` (commercial monthly allowance),
   - `subscription_plans.daily_search_limit` (internal anti-abuse cap, UTC day),
   - `subscription_plans.max_results_per_query` (people returned per search).
   - Accounting is **count-based, not debit-based**: `User::remaining_searches` and
     `remaining_daily_searches` are computed as `limit − count(search_history rows
     in the period)`. **The `SearchHistory` row IS the charge.** There is no
     explicit credit decrement in the search path.
2. **Credit wallets** (two, in the shared `credit_transactions` ledger, split by `type`):
   - **Reveal** wallet: `users.reveal_monthly_credits` + `users.reveal_topup_credits`
     (`reveal_*` transaction types).
   - **AI-gen** wallet: `users.ai_gen_monthly_credits` + `users.ai_gen_topup_credits`
     (`ai_gen_*` transaction types).
   - Deduction order is **monthly first, then top-up**, per wallet, concurrency-safe
     (`DB::transaction` + `lockForUpdate`).

---

## Search flow (verified execution order)

Single entry point: `POST /api/people/search` → `PeopleController@search`
(`routes/api.php`, `auth:sanctum`).

1. **Validate + normalize** filters; reject empty / ultra-broad / weak-location-only
   with `422`.
2. **Usage gates** (`429`): reject when monthly **or** daily allowance is exhausted;
   rejected searches consume nothing.
3. **Immediate local path** — `performLocalPersonSearch()`:
   - Query `people` (with all related rich tables) by name/company/title/location,
     capped at `max_results_per_query`.
   - If results are **empty** → return `null` (no writes, no history, no charge);
     flow falls through to the scraper path.
   - If results **found** → compute reveal status → transform → **`SearchHistory::create`**
     (this is the charge) → return `type='local_search'`, `jobUuid=null`.
4. **Scraper path** — only when the local path returned null:
   - If `allowAdvanceSearch=false` → return `no_results` (no job).
   - Else `performAdvancedLeadSearch()` → check the `leads` cache → create a
     `scraper_jobs` row (or **dedup** to an identical in-flight one — see below) →
     return `202 scraper_triggered` with `jobUuid`.

### Location filtering

Local people search matches location input against complete comma-separated
location components, not arbitrary substrings. For example, `uk` resolves to the
United Kingdom and does not match `Milwaukee`. UK searches also include locations
whose component is England, Scotland, Wales, or Northern Ireland when the record's
`country_code` is absent or identifies the UK (`GB`, `UK`, or `GBR`). City and
region searches likewise match a complete component, and supported country aliases
are normalized before matching.

The current people data remains free-text with an optional `country_code`; this
fix deliberately avoids guessing coordinates or place IDs from legacy values.
If the search UI adds location autocomplete, it should pass a selected canonical
place/country code rather than treating partial text as a resolved place.

**Job-completion re-run:** React polls `GET /api/scraper-jobs/{job_uuid}`; on
`completed` it re-runs `performSearch(filters, false)`, which now hits the local
path (promoted people exist), writes a `SearchHistory` row, and returns results —
the **same** credit(history)-→-return flow as a direct search.

### Two search types (user-facing vs. mechanism)

- A search that returns straight from `people` has **no** scraper job but **does**
  create a `SearchHistory` record.
- A search that needed a scraper job **only** produces a `SearchHistory` record after
  the worker completes and React re-runs. **A failed job writes no `SearchHistory`
  row and no failed marker today** — the only trace is the `scraper_jobs` row itself.

---

## Scraper-job dedup (case/whitespace-insensitive, cross-user)

Implemented in `performAdvancedLeadSearch()`. An EQUIVALENT in-flight job
(`pending`/`processing`) is reused rather than re-submitting a duplicate scrape:

- **Canonicalizer** `normalizeSearchFilter(?string): ?string`:
  `null → null`; `preg_replace('/\s+/',' ',trim($value))`; `'' → null`;
  else `mb_strtolower`. Applied once to `name/title/company/location`, used for
  **both** the dedup `<=>` comparison **and** `ScraperJob::create` storage.
- **Collation-independent** (PHP lowercases both sides) so a future `scraper_jobs`
  collation change cannot break dedup.
- **Match rule:** only `pending`/`processing` jobs; a new job is created when any
  parameter's presence/value differs (which changes the Serper query → different
  results). Case-only / whitespace-only variations dedup (Serp ignores case/spacing).
- **Cross-user:** a non-owner who submits an equivalent query gets a
  `scraper_job_subscribers` row and reuses the existing `job_uuid` — no duplicate job.
- `people` table and reveal/subscriber/search-accounting logic are NOT touched by
  the dedup change.

---

## Job lifecycle & worker interaction

`scraper_jobs.status`: `pending → processing → completed | failed` (enum).

- **pending** — created by Laravel (store canonical filters + `search_params`).
- **processing** — set by the worker when it claims the job and binds discovered
  leads atomically (`claim_and_save_leads`), which also sets `started_at`.
- **completed / failed** — owned by the worker (`_evaluate_job`):
  - success (≥1 promoted/enriched) → `promoted` leads, then `completed`, `progress=100`,
    `completed_at` set.
  - all leads failed → `failed` (the worker does **not** populate `error_message`).
- **progress** is derived from the lead-state distribution (
  `20·pending + 45·submitted + 60·ready + 80·enriched`, monotonic floor, `100` on
  finalize).

`leads.status` is an **open VARCHAR** vocabulary (not an enum):
`pending → enrichment_submitted → enrichment_ready → enriched → promoted`, plus
terminal `failed` (per-input `dead_page`). A `completed` job can have partial lead
failures (e.g. 49 discovered / 42 promoted / 7 failed).

---

## API surface (auth: `auth:sanctum` unless noted)

**Auth / user**
- `POST /api/register`, `POST /api/login` (public)
- `GET /api/user/profile`, `POST /api/logout`, `PUT /api/user/profile`
- `GET /api/user/credits` (reveal wallet only), `PUT /api/user/subscription`

**People search**
- `POST /api/people/search` — the main search (local + scraper trigger + dedup)
- `GET /api/people/{id}` — full person + rich profile
- `GET /api/my-contacts` — user's saved/revealed contacts

**Scraper jobs**
- `GET /api/scraper-jobs` — **list** (owner + subscribed), compact summaries with
  SQL-level `leads_discovered/promoted/failed/enriched` counts, pagination
  (`per_page`,`page`), filter (`status=all|active|finished|<state>`), sort
  (`date|started|completed`).
- `GET /api/scraper-jobs/{job_uuid}` — **detail** (includes full `leads[]`; owner or
  subscriber only).

**Reveal (contact email/phone)**
- `POST /api/people/{personId}/reveal` — creates an `email_scraper_jobs` row
  (different table); poll via `GET /api/scraper/jobs/{jobUuid}/progress`.

**AI message composer** (see `agent.md`)
- `GET/POST /api/people/{contactId}/message-context | generate-message`
- `GET /api/people/{contactId}/generated-messages`
- `GET|PATCH /api/generated-messages/{id}`, `GET /api/generated-messages`

**Plans / top-up / history / misc**
- `GET /api/plans`, `GET /api/topup-packages`, `POST /api/topup/purchase`
- `GET /api/search/history` (+ `DELETE` single/bulk)
- `GET /api/analytics`, `GET|POST /api/connections`, exports, etc.
- `POST /api/stripe/webhook` (public; signature-verified)

---

## Plans (DB-driven)

`subscription_plans` (seeded by `SubscriptionPlanSeeder`):

| Plan | Price | Reveal credits/mo | AI-gen/mo | Monthly search | Daily search | Max results |
|---|---|---|---|---|---|---|
| Starter | $19 | 300 | 100 | 1,000 | 200 | 30 |
| Pro | $49 | 1,000 | 300 | 10,000 | 800 | 50 |
| Enterprise | $99 | 5,000 | 1,000 | 50,000 | 2,400 | 70 |

Stripe price IDs are still placeholders (`.env`); `payment_gateway_required` /
`topup_packages.stripe_price_id` gate paid packages until real billing is wired.

---

## Testing

```bash
php artisan test                      # full suite
php artisan test --filter ScraperJobListTest    # scraper-jobs list endpoint
php artisan test --filter ScraperJobDedupTest   # dedup normalization
```

- Tests run against an **isolated** DB (`people_search_gui_test`) — see the
  `config/database.php` gate (`APP_ENV === 'testing'` → `DB_TEST_DATABASE`). The
  real `people_search_gui` is never touched by tests.
- **Known pre-existing red baseline:** several feature-test classes hand-build
  minimal schemas that collide with the fully-migrated test DB (`SQLSTATE 3730
  Cannot drop table 'users' ...`). This is unrelated to the scraper-job/dedup
  features, which stay green (`ScraperJobListTest` 4/4, `ScraperJobDedupTest` 8/8).

---

## Getting started

1. Configure `.env` (MySQL): `DB_CONNECTION=mysql`, `DB_DATABASE=people_search_gui`,
   `DB_USERNAME`/`DB_PASSWORD` (Laragon dev user `lalith`). Copy an APP_KEY if
   missing (`php artisan key:generate`).
2. `composer install`
3. Serve: `php artisan serve` (default `http://localhost:8000`).
4. Frontend dev server relies on `FRONTEND_URL` (e.g. `http://localhost:5173`).

> **Do not** run `php artisan migrate` against a server where the schema already
> exists only in the live DB (see `server_db_todos.txt` for the scraper pipeline's
> additive production schema changes — the local `database/migrations/` set was
> regenerated to match the live schema).

---

## Security & operational notes

- Never commit `.env` (it contains a real DeepSeek key / Stripe placeholders);
  `.gitignore` covers it.
- Sanctum stores tokens as SHA-256 hashes; the plaintext bearer is only returned at
  creation — do not assume you can recover a token from the DB.
- **Known env quirk:** the `auth:sanctum` middleware tries to redirect unauthenticated
  requests to a route *named* `login`, which this API-only app does not define →
  unauthenticated requests to protected endpoints return **500** (not 401) in a
  browser context. Authenticated clients are unaffected. This is a pre-existing,
  app-wide issue, not specific to any one endpoint.

---

## Related repos / sources of truth

- `agent.md` — authoritative feature spec (credits, plans, AI messages, search
  entitlements, scraper-job dedup).
- Python worker: `M:\Projects\python\psa_scraper\psascraper` (`server_db_todos.txt`
  tracks production DB schema additions).
- React frontend: `M:\Projects\React\people-search-vite` (`agent.md` is its SOT).
- Long-term memory / daily notes: `~/.openclaw/workspace` (`MEMORY.md`,
  `memory/*.md`) document decisions, freezes, and the scraper-worker overhaul.

# Extended Implementation — Post-Frozen Design Notes (Step-1 advanced search)

> **NOT FROZEN / NOT APPROVED FOR EXECUTION.** This file records design decisions and analysis made
> AFTER the 2026-09-09 frozen baseline (`docs/SEARCH_JOBS_ARCHITECTURE.md` + `docs/SEARCH_JOBS_IMPLEMENTATION_ORDER.md`).
> It extends/supersedes those docs where noted below, but the L0–L7 frozen plan in
> `SEARCH_JOBS_IMPLEMENTATION_ORDER.md` is UNCHANGED and remains the build plan. No layer in the
> frozen plan is altered by this file.
>
> **STATUS (2026-09-19): still PARKED.** The single-provider (OurScraper) Search-Jobs build is now
> COMPLETE (Laravel L1a/L4/L5 + React L6 done; see `SEARCH_JOBS_IMPLEMENTATION_ORDER.md` §7). The
> multi-provider chaining in this file was NOT implemented and its §3 "resolve before L1" items
> (own_api provider code, idempotency scope, fallback-trigger rule) were NOT required for the
> single-provider build — `search_provider_attempts` was created as frozen without them. Reopen this
> file only if multi-provider fallback/chaining becomes a real requirement; at that point revisit
> the §3 items and possibly a re-freeze of the attempts-table semantics.
>
> Authoritative working/decision record that fed this: `workspace/search-jobs-contract-notes.md`
> (see DECISION + CONFLICT ANALYSIS sections dated 2026-09-09).

Scope rule: this file is for FUTURE-PHASE behaviour (provider fallback/chaining, admin provider
controls, multi-provider orchestration). Nothing here changes what Layer 1 (L1) builds unless the
"Resolve before L1 attempts-table migration" note below is honoured first.

> **DEFERRAL (owner, 2026-09-09): this file and its decisions are PARKED and NOT to be mixed into
> active work.** Do not pull §3 definitions #1–#3 (own_api code, idempotency scope, fallback-trigger)
> into the current build or L1 migration. OWN-API (OurScraper) single-provider work — Python side +
> scraper service + Laravel-side provider integration + tests — is completed FIRST on the frozen plan.
> Only after the own API is done, tested, and drawn out of these docs as a solved quantity (so this
> doc then fits the proven single-provider pattern, and chaining extends a working base) is THIS file
> to be reopened and acted on.

---

## 1. Decisions captured post-freeze (2026-09-09)

1. **No `DataFoundBy`/`data_found_by` column on `search_jobs`.** Which provider FOUND the data is
   DERIVED from `search_provider_attempts` (the attempt whose state/outcome is the successful one).
   Used ONLY for admin-side investigation/forensics — NEVER exposed to React/customer UI.
   Escape hatch (not now): if admins later want it at-a-glance, add denormalized `data_found_by`
   (snake_case canonical code) written only on attempt success.
2. **Common Laravel provider parent + fallback chaining (admin-tunable).**
   - All data-finding invokes an API provider through ONE common parent (`SearchProvider[Contract]`)
     that all concrete provider services inherit. Future APIs (Apollo, etc.) = new child class.
   - Behaviour = FALLBACK/CHAIN: job tries provider A; on fail/empty falls to B, then C, etc.
   - Admins can ENABLE/DISABLE an API and re-order the fallback priority at RUNTIME (DB-backed
     provider catalog keyed by provider code; order never hardcoded; no redeploy).
   - Providers are UNIFORMLY remote (even our own path is Laravel → HTTP → internal Scraper API by
     the no-direct-DB rule). Do NOT model remote-vs-local as distinct kinds; the parent abstracts
     the lifecycle (start/status/results/usable-count/errors); each child owns auth + parsing.
   - `current_provider` on `search_jobs` = "provider currently in flight" — correct for chaining; it
     advances as the job falls through. Full chain history lives in `search_provider_attempts`.

---

## 2. Conflict analysis — chaining vs. frozen docs (summary)

No conflict with: data ownership, people HARD RULE, `promoted_data` handoff, ack/`download_status`,
HTTP/no-direct-DB boundary. The genuine tension is LIFECYCLE semantics — the frozen docs fuse
"provider-attempt" and "job" into one lifecycle; chaining splits them into TWO levels.

- **T1 `failed` terminal mapping:** frozen says provider `failed` → job `failed`. Chaining needs a
  provider failure to be NON-TERMINAL (advance the chain); the JOB only terminals `failed` when the
  WHOLE enabled chain is exhausted.
- **T2 internal scraper = one link in a longer chain:** the scraper engine's native
  lifecycle/states/Python flow become THAT ONE ATTEMPT's lifecycle; the job carries a chain-level
  lifecycle above it. Keep engine states as per-attempt facts; do not conflate "scraper failed"
  with "search job failed".
- **T3 `no_results` per-provider:** an EMPTY provider is a continue-trigger, not an answer; only a
  whole-chain-empty surfaces `no_results` to React.

Full wording for these is in `workspace/search-jobs-contract-notes.md` → "CONFLICT ANALYSIS…".

---

## 3. Open definitions to resolve — with importance for Layer 1 (L1) timing

The frozen L1 (1a) creates `search_provider_attempts`. Four items are currently silent in the frozen
docs but matter at/around L1:

1. **`own_api` provider code** — frozen provider vocabulary is Prospeo/Coresignal/Anysite/OurScraper;
   `own_api` is NOT listed but is a first-class chainable provider per decision #2. Add it.
2. **Idempotency scope** — `search_provider_attempts` has `UNIQUE(idempotency_key)` at ATTEMPT level,
   but the scraper-API contract's `idempotencyKey` reads job-oriented. Decide per-job vs per-(job,
   attempt), kept consistent across the attempt table AND the scraper API contract.
3. **Fallback-trigger rule** — what advances A → B: permanent error only, or also empty results and/or
   attempt timeout? Pick an explicit rule set.
4. **Whole-chain budget** — max providers per job and/or max total chain time; DISTINCT from the
   per-provider safety timeout (already mandated) and NOT a forbidden Laravel-level scraper retry.

⚠️ **Resolve items 1, 2, 3 before finalizing the L1 attempts-table migration** (cheapest point to add
columns / set semantics). Item 4 is a boundary policy that does not block L1's schema but should be
settled before the chain runner (L4+ orchestration) is built. If deferred, do NOT silently widen the
frozen L1 schema later without a re-freeze.

---

## 4. Impact on the frozen L0–L7 layers

- **L0 baseline** — unaffected.
- **L1 DB** — unaffected in content; only the "Resolve before migration" caveats in §3 apply.
- **L2 / L3 Python + Scraper API** — unaffected. Chaining is Laravel-side orchestration; the scraper
  API is just ONE provider backend and does not change.
- **L4 Laravel top layer** — the natural home for the provider parent + chain runner. The frozen L4
  already names the `SearchProvider` contract + `OurScraperProvider`; chaining generalizes the
  manager to a multi-provider, ordered, admin-enabled set. Build single-provider first, then generalize.
- **L5 / L6 wiring + React** — unaffected at handoff semantics; `no_results`/`failed` meanings gain
  the chain-level interpretation in §2 (whole-chain empty / whole-chain failed).
- **L7 retirement/hardening** — unchanged.

Net: the frozen plan stands. This file only refines FUTURE layers (notably L4) and guards L1 against
schema/semantics drift.

---

## 5. Admin provider-controls sketch (future, NOT in frozen plan)

DB-backed catalog (e.g. provider config rows) storing per provider: code, enabled flag, priority/order,
auth/credentials ref, per-provider timeout. Runtime toggles + re-order → chain order for new search
jobs. No static priority in code. UI is admin-side only; never customer-visible.

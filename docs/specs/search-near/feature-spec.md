# Feature Spec: search-near

> The *what & why*. Disposable — this dies once the feature ships and its behaviour lives in tests +
> code. Must not contradict the [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `search-near` — Phase 3 item 5 of 11 ([roadmap](../../roadmap.md) §Phase 3)
- **Bounded context(s):** **Search** (owns the rule: what "near" means, which centres and radii
  survive, the predicate in the one fragment). **Notification** (an alert criterion gains `near`;
  `AlertCriteria` and `BrowseParameters` move together, ADR-0033). **Listing** is read, not changed
  (its `location_*` columns, ADR-0039). Search still has **no aggregate** — it writes nothing, so it
  has no consistency boundary; its policies are value objects and pure functions (ADR-0023).
- **Related PRD items:** the Phase 3 gate's "local search"; PRD §"Max" scenario; FR-1 (faceted
  search) + FR-4's geo layer.
- **Status:** Approved 2026-12-12 — owner accepted the recommended defaults for Q1–Q6
- **Date:** 2026-12-12

## Owner questions — answered 2026-12-12: recommended default taken for every one

| # | Question | Options | **Recommended default** and why |
|---|---|---|---|
| Q1 | **Where does the centre come from?** The roadmap says "a gazetteer town or the browser's position". | (a) **Coordinates in the URL**: two inputs (JS-free) + a "Use my location" button (browser geolocation, progressive enhancement); (b) a **bundled gazetteer** (GeoNames `cities15000`, a town picker); (c) a **map** on `/browse` (slice 3b's pin picker) | **(a).** No dataset, no import, no table without an owner (Constitution §4 has no home for reference data — ADR-0039 rejected the same gazetteer for the same reasons), no `MapPort`. (b) is a slice of its own with its own ADR (`search-near-town`) and is not foreclosed: a town picker would only fill the same two inputs. (c) puts Leaflet and tile requests on the busiest page and is ADR-0038's third-map extract trigger. JS-free typing of coordinates is a poor UX, honestly stated: the button is the real path; the inputs are the fallback and the shareable state. |
| Q2 | **Snap the centre?** A searcher's position ends up in the URL (browser history, the box's nginx access log) and, for an alert, **in a stored row**. | (a) **snap to the listings' 0.05° grid** (≈ 5.6 km cells); (b) 0.01° (≈ 1.1 km); (c) no snapping | **(a).** "A position on muzbar is always an area" — one grid, one constant, the same privacy argument as ADR-0039 for the *searcher*. The JS snaps **before** it writes the inputs, so the precise position never leaves the browser; the Domain snaps again, so typed coordinates are coarse too. Cost: tolerance (Q3). |
| Q3 | **Radius values** | (a) **fixed set `10, 25, 50, 100, 250` km**, a `<select>`; (b) add `5`; (c) free integer input | **(a).** A fixed set is lazier and safer than free input (one allow-list, no clamp, a bounded plan space for the benchmark). Both ends are grid areas, so a distance is off by **≤ 7.9 km** at worst (≤ 6.3 km at 59° N) — a 5 km radius would promise a precision the data does not have. (Listing-location's Q2 guessed 5 km before the centre was also snapped; this supersedes that guess.) |
| Q4 | **Order of results with "near" on** | (a) **newest first, unchanged** (S-8); (b) nearest first | **(a).** "Near" is a filter, like text (S-17: a filter, never a ranker). Distance ordering is a second `ORDER BY` the benchmark has not measured, and `search-featured-first` (item 7) changes ordering next anyway — one ordering decision, there. `ponytail:` nearest-first. |
| Q5 | **Default radius in the select** when no near filter is set | 10 · **25** · 50 | **25 km** — a city and its suburbs. A template literal. |
| Q6 | **When is the box benchmark run?** | (a) **after deploy, on the deployed SHA**, logged before item 5 is ticked; (b) on the branch image before merge | **(a)** — ADR-0026 d.2 ("the deployed image SHA"). The slice passes `/verify` with B10 seeded, scripted and run locally; the roadmap box is ticked only when the box run is logged PASS (search-ui's AC-0 precedent). |

Everything below is written for the recommended defaults. A different Q1 changes the plan and the
ADR; Q2–Q5 change one constant or one line each.

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Centre** | The point a search is "near": a latitude/longitude **snapped to the 0.05° grid** (S-21). Never the searcher's precise position — that exists only in their browser. | A listing's location (an area a seller chose); Directory's `GeoPoint` (a business's exact address). |
| **Radius** | One of `Near::RADII_KM` = `10, 25, 50, 100, 250` km. | A bounding box (`/places`' viewport, ADR-0038). |
| **Near filter** | Centre + radius, both valid, or nothing. VO `Search\ValueObject\Near`. URL `near[lat]`, `near[lng]`, `near[km]`. | A facet (no counts of its own, never omitted from a count). |
| **Within** | The great-circle (haversine) distance between the listing's **stored area** and the centre is **≤** the radius (S-22). Edges inclusive. | Distance from the seller's real pin (unknowable by design). |
| **Located listing** | A listing with both `location_*` columns set (ADR-0039). Only located listings can be within anything. | — |

## User story

As a **buyer**, I want **to see only gear within N km of me** so that **I can meet the seller and try
it before I pay**.

As a **member with a search alert**, I want **the alert to respect the same distance** so that **I am
not mailed about gear on the other side of the country**.

## In scope

- `Search\ValueObject\Near` (centre + radius): parsed in `FilterRequest::parse()` (drop, never refuse —
  S-5's rule), carried by `FacetedQuery` independently of the schema (like price and text).
- The predicate in `PostgresSearch::matching()`'s **one fragment**: so the total, the hits, every facet
  count and `hit()` (S-20, alert matching) all respect it. Never subject to `$omit`.
- `BrowseParameters`: `near` shape in `fromArray()`, `wellShaped`, and `survivingOf()`.
- `/browse` UI: a "Near" fieldset in `form.search-facets` (two text inputs + a radius select), a
  "Use my location" button rendered `hidden` and revealed by the existing `search` controller; every
  `/browse` link that carries filters carries `near` (except "Clear filters").
- `AlertCriteria` gains an optional `near` part; `/alerts` describes it and explains a paused one.
- Benchmark: the seeder gives listings locations; a gating scenario **B10** (radius) in the seeder
  and `bench/search.js`; runbook updated.

## Non-goals (explicit — hold the line)

- **No gazetteer, no town names, no geocoding, no `MapPort`** (Q1). No map on `/browse`.
- **No distance ordering** (Q4) and **no distance shown** on hits.
- **No index and no migration** unless B10 fails on the box (ADR-0026 d.4: measure, then tune).
- **No "near" on `/places`** (it has a viewport already) and no change to Directory.
- **No change to Listing**: no new column, no required location, no backfill (ADR-0039 d.4).
- **No stored precise position anywhere** — no `localStorage`, cookie or session; no server-side
  "remember my location".
- No change to the `browse` limiter or the statement budget (near adds a clause, not a statement).
- No antimeridian or pole special-casing beyond what the haversine formula already does.

## Acceptance criteria (the Definition of Done checklist)

**The value object (Domain, no kernel)**

- [ ] **AC-1 (S-21 snap):** `Near::fromRequest(['lat' => '59.334567', 'lng' => '18.071234', 'km' => '25'])`
  holds exactly `59.35, 18.05, 25`; `('-0.01', '-0.02', '10')` → `0.0, 0.0` (never `-0.0`);
  `('89.99', '179.99', '250')` → `90.0, 180.0`. No method returns the unsnapped value.
- [ ] **AC-2 (S-21 drop, never throw):** each of these yields `null` and throws nothing: any part
  missing or blank; `km` not in `RADII_KM` (`5`, `7`, `0`, `-25`, `25.0`, `1000`); lat/lng off
  `Location`'s grammar (`1e1`, `0x1A`, `.5`, `+57.7`, `NAN`, `57,7`, `"57.7\n"`, non-ASCII digits,
  33 bytes); latitude outside `[-90, 90]` or longitude outside `[-180, 180]` **before** snapping
  (`90.01` is dropped, not snapped to 90). `km` `'025'` is `25` (format only).
- [ ] **AC-3 (grid = Listing's):** a mirror test asserts `Near::GRID_DEGREES === Location::GRID_DEGREES`
  and that `Near` and `Location` snap a sweep of ≥ 2 000 inputs to the same point (the tolerance
  statement depends on one grid).
- [ ] **AC-4 (bound):** `Near::haversineBound()` equals `sin²(km / (2 · 6371.0088))` for each radius
  (to 1e-15 relative).

**Search (adapter against a real database)**

- [ ] **AC-5 (S-22 within):** centre `59.35, 18.05`, radius 25: a listing at the same area matches; one
  at `59.50, 18.05` (≈ 16.7 km N) matches; one at `59.60, 18.05` (≈ 27.8 km) does not; one at
  `59.35, 18.45` (≈ 22.7 km E) matches; one at `59.35, 18.55` (≈ 28.4 km E) does not; a listing with no
  location does not. Without the near filter, all six match.
- [ ] **AC-6 (antimeridian, no special case):** centre `0.00, 179.95`, radius 25: a listing at
  `0.00, -179.95` (≈ 11.1 km) matches.
- [ ] **AC-7 (everywhere in the fragment):** with near + one selected choice facet, the total, the hit
  list, the **selected** facet's disjunctive counts and an unselected facet's counts all exclude the
  out-of-radius listing; `hit()` returns `null` for it and the hit for an in-radius one.
- [ ] **AC-8 (no category, no statement):** near works with no category and with text and price; the
  request's statement count equals the same request without near (≤ 5 + k, ADR-0023).
- [ ] **AC-9 (S-19 kept):** an expired listing inside the radius is not matched.

**`/browse` (HTTP)**

- [ ] **AC-10:** `GET /browse?near[lat]=59.334567&near[lng]=18.071234&near[km]=25` → 200; `<main>`'s
  `data-search-url` and every carried link contain `near[lat]=59.35&near[lng]=18.05&near[km]=25`
  (url-encoded), never `59.334567`; the inputs show `59.35` / `18.05` and `25` is selected.
- [ ] **AC-11 (drop, never refuse):** `near=x`, `near[lat][]=1`, `near[km]=7`, `near[lat]=91`, a
  missing `lng` → 200, the result equals `/browse` without near, the URL carries no `near`. No 400.
- [ ] **AC-12 (links):** on a near page, the breadcrumb, child-category, pager and "Search all
  categories" links carry `near`; "Clear filters" does not. (A scan of every `href` under `<main>`.)
- [ ] **AC-13 (controls):** ids `search-near-lat`, `search-near-lng`, `search-near-km`; the select lists
  exactly `RADII_KM` with `25` selected when no near is in force; the inputs are `type="text"
  inputmode="decimal"` with no `min`/`max`/`pattern` (the VO is the only parser); a help line says the
  centre is rounded to about 5 km and that only listings with a location are shown while it is on.
- [ ] **AC-14 (button):** `button#search-near-locate` is rendered with the `hidden` attribute and
  `type="button"`; without JS the page is fully usable through the inputs.
- [ ] **AC-15 (enhancement, scans of `search_controller.js`):** a `locate` action uses
  `navigator.geolocation.getCurrentPosition` once per click; snaps with `Math.round(x / 0.05) * 0.05`
  and writes `toFixed(2)` — **no other write of a coordinate**; no `watchPosition`, no
  `localStorage`/`sessionStorage`/`document.cookie`, no `fetch` of its own (it calls the existing
  `update()`), still no `input` listener. The near text inputs search on submit only (like `search-q`)
  and keep their typed values across a swap.
- [ ] **AC-16 (privacy of logs):** after AC-10's request, `59.334567` appears in no `app`-channel log
  record and in no Sentry event (`RecordingSentryTransport`); Umami's snippet keeps
  `data-exclude-search="true"` (scan unchanged).

**Alerts (Notification)**

- [ ] **AC-17 (N-12 shape):** `AlertCriteria::fromQuery(…, near: ['lat' => '59.35', 'lng' => '18.05', 'km' => '25'])`
  round-trips through `toQuery()`; `'59.3'` canonicalises to `'59.30'`, `'-0.00'` to `'0.00'`,
  `'025'` to `'25'`. **Refused** (`InvalidAlertCriteria`): a missing part, a blank part, an extra key,
  `59.333` (3 decimals), `1e1`, `km` `'x'`, a non-array `near`. `near` with all three parts absent or
  blank is absent. A near-only criteria is not empty (N-3).
- [ ] **AC-18 (stored alerts untouched):** Q0's `key()` literal (`AlertCriteriaTest`) still passes; for
  every criteria without `near`, `toQuery()` has no `near` key; a stored `jsonb` row without `near`
  hydrates unchanged.
- [ ] **AC-19 (subscribe from a near page):** signed in, a 0-result near page's slot posts the
  surviving query including `near`; the stored criteria equal it; `/alerts` shows it **not paused**,
  described as "… · Within 25 km of 59.35, 18.05 · …" (after price, before text).
- [ ] **AC-20 (refuse on POST):** `POST /alerts` with `near=x` or `near[lat][]=1` → 422 (`wellShaped`),
  nothing stored; with `near[km]=x` → 422 (`fromQuery()`), nothing stored, no limiter token spent.
- [ ] **AC-21 (dormant):** an alert stored with `near[km]=7` (forged; Search drops it) is **Paused** on
  `/alerts` with "the distance filter can no longer be used", and matches nothing (N-9); `/alerts`
  renders (no `UnhandledMatchError`).
- [ ] **AC-22 (matching):** `ListingPublished` for a listing inside an alert's radius mails once; for
  one outside, or with no location, mails nothing (through `MatchSearchAlertsHandler` + `hit()`).

**Benchmark**

- [ ] **AC-23 (seed):** `muzbar:search:seed-benchmark --listings=1000 --seed=1` gives ≈ 80 % of
  listings (live and expired) a location, drawn **without** `mt_rand` (B1–B9 URLs for a given seed
  unchanged by this slice), through the real handlers; prints **B10** URLs: near-only 25 km and
  250 km around the densest centre, and a root category + 50 km. B10 is gating in `bench/search.js`
  (only B9 is excluded) with a body check that the page shows a result count.
- [ ] **AC-24 (box, Q6):** after deploy, ADR-0026's procedure (10 000 live + 10 000 expired, 10 req/s
  open, service → explain → load): **B1–B8 and B10 p95 < 200 ms**, 0 failed, 0 dropped, logged in
  docs/infrastructure.md's results log with B10's plan (a seq scan recorded with its row count, not
  "fixed").

**Isolation, docs, mutations**

- [ ] **AC-25:** `SearchIsolationTest`, `NotificationIsolationTest`, `ListingIsolationTest` green;
  `Infrastructure/Search` still selects no `seller_id` and writes nothing; Search imports nothing from
  `App\Domain\Listing` (the mirror test lives in `tests/`).
- [ ] **AC-26:** every mutation (a)–(t) in the technical plan is killed by a named test.
- [ ] **AC-27 (hand-check in Chromium, recorded in the PR):** (1) "Use my location", allowed → inputs
  show 2-decimal grid values, one update, the address bar has `near`; (2) denied → the status line says
  so, nothing changes; (3) JS off → the button is absent, typing + "Apply filters" works; (4) change the
  radius → one debounced update; (5) a 0-result near page → subscribe → `/alerts` shows the distance.

## Failure contract

| Condition | Expected behaviour |
|---|---|
| Any near part missing, blank, malformed, out of range, radius not allowed | `/browse`: 200 without the near filter, no `near` in any built URL (S-21). Never a 400, never a clamp. |
| Hostile shape (`near=x`, `near[lat][]=1`) on `/browse` | 200, near dropped (BrowseParameters reads shapes only — no `InputBag` getter). |
| Same on `POST /alerts` | 422 "This search can't be saved as an alert.", nothing stored, no token spent (ADR-0033 d.3). |
| A stored alert's near no longer survives (forged, or a future radius-set change) | Paused on `/alerts` ("the distance filter can no longer be used"); matches nothing (N-8/N-9). Never rewritten. |
| Geolocation denied, unavailable, timed out, or not a secure context | Status line: "Your location is not available. Enter coordinates instead."; inputs untouched; no request. |
| Geolocation API absent | The button stays `hidden`. |
| No listing in the radius has a location | The 0-result state (search-ui), alert slot included. |
| A listing's location is cleared after an alert matched it | Nothing (notices are once per listing, ADR-0034); future matches exclude it. |
| Float edge: centre at a pole, or 180/-180 | Haversine handles it; no division, no `asin`/`acos` (no SQL domain error possible). |

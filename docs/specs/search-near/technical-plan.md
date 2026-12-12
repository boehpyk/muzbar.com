# Technical Plan: search-near

> The *how*. Disposable. Approved with the feature-spec before any code. DDD canonical order.
> Written for the recommended defaults of Q1–Q6.

## Decisions (D1–D10)

- **D1 — No gazetteer: the centre is two numbers in the URL (Q1).** `near[lat]`, `near[lng]`,
  `near[km]`. Sources: typing (JS-free) or "Use my location" (browser geolocation, in the existing
  `search` controller). A town picker later would only fill the same two inputs — no URL, rule or
  alert change. No `MapPort` (Constitution §3: no PHP calls a map service).
- **D2 — The centre is a grid area, snapped in Search's Domain (S-21, Q2).** `Near::fromRequest()` is
  `Location::fromInput()`'s grammar, range check (before the snap) and snap formula
  `round(round($d / 0.05) * 0.05, 2) + 0.0` **copied** under Search's name (ADR-0019 d.1: never import
  Listing's VO). The browser snaps too, *before* it writes (D8), so the precise position never enters a
  URL, a log or an alert. The server snap is the authority; the JS snap is privacy. Pinned by a mirror
  test (`NearMirrorTest`, `CurrencyMirrorTest`'s shape) — not a scan of the regex, since Search's copy
  drops instead of refusing and the pin picker does not judge it.
- **D3 — Radius from a fixed set; anything else drops the whole filter (S-21, Q3).**
  `Near::RADII_KM = [10, 25, 50, 100, 250]`. No clamp, no nearest-allowed: a dropped filter is a
  broader page for one view (S-5's rule); a clamped one would be a different search with the user's
  URL on it.
- **D4 — "Within" is haversine on the stored columns, in SQL, with the bound computed in PHP (S-22).**
  In the one fragment:
  ```sql
  AND l.location_latitude IS NOT NULL
  AND power(sin(radians(l.location_latitude - :near_lat) / 2), 2)
      + cos(radians(:near_lat)) * cos(radians(l.location_latitude))
        * power(sin(radians(l.location_longitude - :near_lng) / 2), 2)
      <= :near_hav
  ```
  `:near_hav = Near::haversineBound() = sin²(km / (2R))`, `R = Near::EARTH_RADIUS_KM = 6371.0088`.
  Comparing haversines instead of distances means **no `asin`/`acos` in SQL** — the spherical law of
  cosines' `acos` errors on `1.0000000000000002` (SQLSTATE 2201F, a 500), haversine's `asin` needs a
  `least(1, …)` guard; comparing `hav` needs neither and is monotonic on `[0, π]` (250 km ≪ πR).
  The `sin²(Δλ/2)` term is periodic, so the antimeridian needs no special case (AC-6). No casts:
  pdo_pgsql sends the parameters untyped and `double precision` arithmetic types them (ADR-0023's
  no-cast rule). **No bounding-box prefilter:** without an index it saves a few trig calls and adds a
  second definition of "near" that must handle the antimeridian; `ponytail:` names it (D10).
  `IS NOT NULL` is explicit although NULL arithmetic already excludes the row — a later `coalesce`
  refactor must not silently include unlocated listings.
- **D5 — Tolerance, stated once (ADR-0039's consequence discharged).** Both ends are grid points, so
  "within N km" is between two **areas**. Each is ≤ 3.93 km from what it stands for (half a cell's
  diagonal at the equator; ≤ 3.13 km at 59° N), so the true distance can differ by ≤ 7.9 km. The help
  line says "rounded to about 5 km"; the smallest radius is 10 km (Q3). Not compensated: widening the
  radius by the tolerance would make every radius a lie in the other direction.
- **D6 — In the one fragment, never omitted (ADR-0023 watch item, ADR-0034 S-20).** After the price
  clause; like price and text it is **no facet's own selection**, so `$omit` never skips it: total,
  hits, every disjunctive count and `hit()` all apply it, with no new statement. `hit()` gets it with
  no code (S-20 is the fragment + `AND l.id = :listing`). The count of "live" stays four.
- **D7 — `AlertCriteria` gains `near`, last, absent when absent (N-12, ADR-0033).** Canonical form
  `{lat: "%.2F", lng: "%.2F", km: "<int>"}`, appended **after `q`** in `toQuery()` so nothing before it
  moves; absent `near` ⇒ no key ⇒ every pre-existing criteria's `toQuery()` and `key()` are
  byte-identical (Q0's pinned literal passes; no `criteria_key` backfill). Refuses partial or
  malformed (never drops). Shape only: whether the centre is in range, on the grid, or the radius
  allowed is **Search's fact** — a forged one is dropped by Search, so the alert is Paused (the
  currency precedent, ADR-0033 d.2). `droppedFrom()` gains a `near` kind (id null).
- **D8 — The `search` controller gets a `locate` action; no new controller.** One click →
  `getCurrentPosition({enableHighAccuracy: false, maximumAge: 600000, timeout: 10000})` → snap →
  write both inputs with `toFixed(2)` → `this.update(this.urlOf(form), 'form')` (the existing path:
  one request, one `browse` token, superseding anything in flight). No new compiled file, so no new
  Dockerfile `ls` or `deploy.yml` fetch (the `search_controller` guards cover it). The two near text
  inputs search **on submit only**, like `search-q` (a lat committed alone would drop near and fetch
  for nothing), and join `fieldValues()` so a swap keeps half-typed coordinates. The radius `<select>`
  is an ordinary debounced change.
- **D9 — Every carried link carries `near`, from one Twig variable.** `browse.html.twig` spells
  `{f: f, r: r, price: price, q: q}` in eight places today; this slice introduces
  `{% set carried = {f: f, r: r, price: price, q: q, near: near} %}` and uses it in each (the
  breadcrumb, children, pager, "Search all categories" — `{q, price}` + `near`, near is
  category-independent). "Clear filters" stays `{category}` only. A link scan (AC-12) is the guard.
- **D10 — No index, no migration; B10 measures (ADR-0026).** At 10 000 rows the near clause is a seq
  scan over `listing_listing` with four trig calls per located row — the same scan B1/B2 already do.
  `ponytail:` in the fragment: on a failing B10, a **latitude band** prefilter
  (`l.location_latitude BETWEEN :near_lat_lo AND :near_lat_hi`, antimeridian-safe; the band computed
  in `Near`) over a partial btree `(location_latitude) WHERE location_latitude IS NOT NULL` — a plain
  column index, no expression (the DBAL re-diff footgun).

## Domain layer (pure PHP)

**Search**

- **Aggregate / entity changes:** none — Search has **no aggregate** (ADR-0023: it writes nothing,
  so there is no consistency boundary to own). The policies live in value objects.
- **Value objects:**
  - **New `Search\ValueObject\Near`** (`final readonly`): `GRID_DEGREES = 0.05`,
    `MAX_INPUT_LENGTH = 32`, `EARTH_RADIUS_KM = 6371.0088`, `RADII_KM = [10, 25, 50, 100, 250]`.
    `fromRequest(array{lat: ?string, lng: ?string, km: ?string}): ?self` — **never throws** (S-21):
    ASCII-space trim (`trim($raw, ' ')`, never `trim()`), grammar `^-?[0-9]{1,3}(?:\.[0-9]+)?$` `/D`
    no `/u`, length cap, range check **before** the snap, latitude first; `km` `^[0-9]{1,4}$/D` then
    `in_array((int) $km, RADII_KM, true)`. Accessors `latitude(): float`, `longitude(): float`,
    `km(): int`, `haversineBound(): float`. Docblock names `Location` as its twin and says why it
    drops where `Location` refuses (a read vs a write — S-12's distinction).
  - **`FilterRequest`:** `parse(…, ?string $text, array $near)` — the new parameter has **no
    default** (a forgotten caller is a compile error, not a silently broader alert match);
    `near(): ?Near`.
  - **`FacetedQuery`:** carries `?Near` from the request **independently of the schema** (like
    `price()`/`text()`), `near(): ?Near`; docblock gains S-21/S-22.
- **Domain events:** none. **Ports:** `SearchPort` unchanged in signature; its docblock gains the
  near bullet (S-22, never omitted, applies to `hit()`).

**Notification**

- **Aggregate:** `SearchAlert` unchanged (criteria are a value; N-4/N-5 unchanged).
- **`AlertCriteria`** (N-12): `fromQuery(?string $category, array $f, array $r, array $price, ?string $q, array $near)`
  — no default. Private `near(array $raw): ?array`: absent ⇔ every part absent or blank; otherwise
  exactly the keys `lat`, `lng`, `km`, each a string (`km` may be an int — `survivingOf()` gives one,
  as `bounds()` already accepts); lat/lng `^-?[0-9]{1,3}(?:\.[0-9]{1,2})?$/D` canonicalised to
  `sprintf('%.2F', (float) $v + 0.0)` (exact — at most two decimals in, so no rounding); `km`
  `^[0-9]{1,4}$/D` canonicalised to `(string) (int)`. Anything else → `InvalidAlertCriteria::refused()`.
  N-3: near alone is a criterion. `toQuery()` appends `near` after `q`. `droppedFrom()`: tolerant
  `keptNear()` (canonicalise, never throw) and `['kind' => 'near', 'id' => null]` when it differs,
  reported after `text`. Docblock shape table gains the `near` line.
- **Port `SearchCriteria`:** unchanged (its `keptOf()` answer gains `near` through `survivingOf()`).
- **Domain events:** none.

## Application layer

- **`Search\Query\BrowseListings`:** `+ array $near` (no default); `BrowseListingsHandler` passes it to
  `FilterRequest::parse()`. Transaction: none (reads).
- **`Notification\Command\SubscribeToSearch`:** `+ array $near` (no default);
  `SubscribeToSearchHandler` passes it to `fromQuery()`. Idempotency unchanged (N-4 via `key()`).
- **`ListSearchAlertsHandler` / `MatchSearchAlertsHandler`:** no code change; the `dropped` kind union
  in phpdoc gains `'near'`.

## Infrastructure layer

- **Persistence:** `PostgresSearch::matching()` gains D4's clause after price (params `near_lat`,
  `near_lng` floats, `near_hav` float; no `$types`, no casts) with the D10 `ponytail:`; class docblock
  gains S-21/S-22. `AlertCriteriaType::convertToPHPValue()` passes `$data['near'] ?? []`. **No
  migration.**
- **`BrowseParameters`:** `public array $near` (`array{lat: ?string, lng: ?string, km: ?string}`, the
  `price()` shape); `wellShaped`: `near` present ⇒ `isStringMap($raw['near'], ['lat', 'lng', 'km'])`;
  `survivingOf()` adds `'near' => [lat: sprintf('%.2F'), lng: sprintf('%.2F'), km: int]` or `[]`.
- **HTTP / UI:**
  - `BrowseController`: passes `$params->near`; renders `near` (surviving) and `radii` (`Near::RADII_KM`).
  - `browse.html.twig`: `searchParams` gains `near`; D9's `carried`; a `fieldset.search-near` after
    price: legend "Near", `#search-near-lat` / `#search-near-lng` (`type="text" inputmode="decimal"`
    `autocomplete="off"`), `select#search-near-km` (`RADII_KM`, `25` selected when none), the
    `hidden` `button#search-near-locate` (`type="button"`, `data-action="search#locate"`), help text
    (D5 + "only listings with a location are shown while this is on").
  - `search_controller.js`: `locate()` (D8); `change()` returns early for `search-near-lat|lng`;
    `fieldValues()` includes them; the button is a `locate` target and
    `locateTargetConnected(button)` un-hides it iff `'geolocation' in navigator` — Stimulus calls it
    for the first render **and** for every swapped-in `<main>`, so no post-swap code is needed;
    status messages "Finding your location…" / "Your location is not available. Enter coordinates
    instead."
  - `SearchAlertController`: passes `$params->near` to `fromQuery()` and `SubscribeToSearch`;
    `description()` adds `Within {km} km of {lat}, {lng}` after price; `pausedReason()` gains the
    `'near' => 'the distance filter can no longer be used'` arm (the `match` has no default — a
    missing arm is an `UnhandledMatchError`, mutation (o)).
  - `_alert_slot.html.twig`: no change (the `hidden` macro already recurses into `near`).
- **Integration:** `SearchCriteriaForNotification::resolve()` passes `$params->near` to `parse()`.
- **Benchmark:** `SeedSearchBenchmarkCommand`: ~80 % of rows get a location from a fixed list of
  ~10 European centres plus an offset of up to ±0.5°, derived from `hash('crc32b', "loc-{$seed}-{$i}")`
  — **never `mt_rand`**, so existing scenario URLs for a seed are unchanged — passed as
  `latitude`/`longitude` strings through `DraftListing`/`ReviseListing` (snapped by the real VO);
  prints `B10`: near-only 25 km and 250 km at the densest centre, root category + 50 km.
  `bench/search.js`: B10 is gating by construction (only B9 is excluded); body check
  `class="search-total"`. Runbook (docs/infrastructure.md §*Search: latency benchmark*) lists B10.
- **Async / schedule / external:** none. **DI wiring:** none new.

## Interface boundary & input contract

| Surface | Accepts | Rejects / drops |
|---|---|---|
| `GET /browse` `near[lat]`, `near[lng]` | `-?[0-9]{1,3}(\.[0-9]+)?`, ≤ 32 bytes, ASCII-space trimmed, lat ∈ [-90, 90], lng ∈ [-180, 180]; snapped to 0.05° | anything else → whole near **dropped**, 200 |
| `GET /browse` `near[km]` | `10`, `25`, `50`, `100`, `250` (leading zeros tolerated) | anything else → whole near dropped |
| `GET /browse` `near` shape | an array of strings | any other shape → dropped (never `InputBag` getters) |
| `POST /alerts` `near` | absent/all blank, or exactly `lat`/`lng` (≤ 2 decimals) + `km` (digits) | malformed shape → 422 (`wellShaped`); partial / extra key / 3 decimals / non-digit km → 422 (`fromQuery`); no token spent |
| Surviving query / stored criteria | `near: {lat: "59.35", lng: "18.05", km: 25 \| "25"}` | — |

## Data & migrations

- **None.** Reads `listing_listing.location_latitude` / `location_longitude` (ADR-0039). No index (D10).
- `notification_search_alert.criteria` rows gain an optional `near` key going forward; existing rows
  are untouched and parse unchanged (AC-18). `criteria_key` unchanged for every existing row.
- Watch list (ADR-0023): a rename or meaning change of `location_*` must grep `Infrastructure/Search`.

## Test plan

- **Domain unit (no kernel):** `NearTest` (AC-1, AC-2, AC-4), `NearMirrorTest` (AC-3),
  `FilterRequestTest` / `FacetedQueryTest` (near carried with and without category),
  `AlertCriteriaTest` (AC-17, AC-18, droppedFrom `near`), `SearchIsolationTest` /
  `NotificationIsolationTest` unchanged and green.
- **Integration (DAMA):** `BrowseNearTest` (new; AC-5–AC-9 against `PostgresSearch`, listings built
  with `ListingFactory` + locations through the aggregate; statement counts via
  `QueryRecordingStatement`), `SearchHitTest` near case.
- **Functional:** `BrowseNearPageTest` (AC-10–AC-14, AC-16), `SubscribeToSearchTest` /
  `PausedAlertTest` / `SearchAlertListTest` near cases (AC-19–AC-21), `AlertMatchTest` near case
  (AC-22), `SeedSearchBenchmarkTest` (AC-23 — B10 present, located share, B1 URLs stable for a seed).
- **Scans:** `SearchUiScanTest` gains AC-15's assertions; `BrowseParametersScanTest` unchanged (no
  consumer rebuilds the query).
- **Performance:** local B10 run (iteration only) during T12; the box run is AC-24 (Q6).
- **Hand-check:** AC-27 in Chromium.

## Mutation list (each must be killed by a named test — AC-26)

| # | Mutation | Killed by |
|---|---|---|
| (a) | `Near` keeps the typed centre (no snap) | `NearTest` snap table; AC-10 URL |
| (b) | Snap with `floor()` | `NearTest` (`59.334567` → 59.30); `NearMirrorTest` sweep |
| (c) | `+ 0.0` dropped (`-0.00` in the URL / alert) | `NearTest`; `AlertCriteriaTest` round-trip |
| (d) | A radius outside `RADII_KM` accepted (or clamped) | `NearTest` (AC-2); AC-11 `near[km]=7` |
| (e) | A malformed part throws instead of dropping | `NearTest`; AC-11 (200, not 500) |
| (f) | Range checked after the snap (`90.01` kept as 90) | `NearTest` (AC-2) |
| (g) | Near clause subject to `$omit` | `BrowseNearTest` selected-facet count (AC-7) |
| (h) | Near clause missing from `hit()` (a second `WHERE` path) | `SearchHitTest` / `AlertMatchTest` (AC-7, AC-22) |
| (i) | Bound `sin²(km / R)` (no `/ 2`) — radius doubled | `BrowseNearTest` 27.8 km case (AC-5); `NearTest` (AC-4) |
| (j) | `cos(lat)` factor dropped — east–west overstated | `BrowseNearTest` 22.7 km E case (AC-5) |
| (k) | A longitude `BETWEEN` prefilter replaces/precedes haversine | `BrowseNearTest` antimeridian (AC-6) |
| (l) | `IS NOT NULL` dropped **and** `coalesce(…, 0)` used (unlocated listings at 0,0 matched near 0,0) | `BrowseNearTest` unlocated listing at centre `0.00, 0.00` |
| (m) | `AlertCriteria` drops a malformed near instead of refusing | `AlertCriteriaTest` (AC-17); AC-20 422 |
| (n) | `toQuery()` emits `near: []` or inserts `near` before `q` for near-less criteria (key drift) | `AlertCriteriaTest` Q0 literal (AC-18) |
| (o) | `pausedReason()` lacks the `near` arm | `PausedAlertTest` (AC-21) |
| (p) | `droppedFrom()` ignores `near` | `AlertCriteriaTest`; AC-21 paused |
| (q) | `SubscribeToSearchHandler` or `SearchCriteriaForNotification` passes `[]` for near | AC-19 (paused at birth) / AC-22 (outside listing mailed) |
| (r) | A carried link omits `near` | `BrowseNearPageTest` link scan (AC-12) |
| (s) | `wellShaped` ignores `near` (`near=x` saved as a broader alert) | AC-20 422 |
| (t) | JS writes the raw position (`toFixed(6)`, no snap), or stores it, or adds an `input` listener | `SearchUiScanTest` (AC-15); hand-check AC-27 (1) |

## ADR

**New: ADR-0040 — "Search near: a snapped centre and a radius from a fixed set, haversine on stored
areas in the one fragment, no gazetteer, no index."** Records D1–D10 (alternatives: gazetteer, map
on `/browse`, unsnapped centre, free radius, `acos`/law of cosines, bbox prefilter, distance order,
PostGIS). Amendments, each a dated paragraph:

- **ADR-0023** — the fragment gains S-21/S-22 (never omitted); `location_*` join the watch list.
- **ADR-0026** — B10 (radius) is a gating scenario; the seeder draws locations without `mt_rand`;
  results after the box run (AC-24).
- **ADR-0028** — the `search` controller gains `locate`; the near inputs search on submit only; control
  ids `search-near-lat|lng|km`.
- **ADR-0033** — `AlertCriteria` gains `near` (N-12), appended after `q`; absent ⇒ `key()` unchanged;
  `near` is a `droppedFrom()` kind; a stored alert may now hold a **grid-snapped position of the
  subscriber** (on the erasure list already, with the row).
- **ADR-0039** — consequence "item 5 must say within N km of the area" discharged (D5: ≤ 7.9 km);
  the gazetteer stays unadopted.
- ADR-0034 needs no amendment (S-20 picks the clause up by construction); its `hit()` docblock gains
  S-22 in the list.

CLAUDE.md: status block + a short "Search near" footgun section (the no-default parameters, the
`match` arm, the JS snap, D9's `carried`, never `acos`).

## Risks / open questions

- Q1–Q6 in the feature spec.
- **Geolocation precision leaks only if the snap is removed** — the JS snap is the only guard between
  the browser's fix and the address bar; AC-15's scan plus hand-check (1) hold it.
- **The nginx access log records the snapped centre with the visitor's `xff`.** A 5 km cell is the
  same coarseness sellers accepted (ADR-0039); Sentry strips query strings and Umami excludes them
  (verified: `SentryEventScrubber::scrubRequest()`, `_analytics.html.twig`).
- **Float parameters through pdo_pgsql** are sent as PHP's shortest round-trip string (e.g.
  `1.9e-6` for `near_hav` at 10 km); PostgreSQL parses that as `double precision`. AC-5 at 10 km is
  the check (add a 10 km case to `BrowseNearTest`).
- **B7 stays the watch item;** B10's no-category 250 km URL is the likely slowest (a full scan with
  trig on every located row). If it fails, D10's `ponytail:` is the first step, re-measured.

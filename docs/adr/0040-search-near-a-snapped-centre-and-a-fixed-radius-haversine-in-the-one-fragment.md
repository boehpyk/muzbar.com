# ADR-0040: Search near — a snapped centre and a radius from a fixed set, haversine on stored areas in the one fragment

- **Status:** Accepted
- **Date:** 2026-12-12
- **Established by** the `search-near` slice ([spec](../specs/search-near/feature-spec.md) Q1–Q6;
  [plan](../specs/search-near/technical-plan.md) D1–D10; owner approved 2026-12-12 every recommended
  default: Q1 coordinates in the URL + "Use my location", no gazetteer; Q2 snap the centre to the
  0.05° grid; Q3 radii 10/25/50/100/250 km; Q4 newest first, unchanged; Q5 25 km by default; Q6 the
  box benchmark after deploy) — Phase 3 item 5.
- **Amends** ADR-0023 (S-21/S-22 in the fragment), ADR-0026 (B10), ADR-0028 (`locate`), ADR-0033
  (`near` in `AlertCriteria`) and ADR-0039 (its item-5 consequence discharged) — see the dated
  2026-12-12 amendments at the foot of each.

## Context

Listings now carry an optional **area** (ADR-0039): a seller's pin snapped to a 0.05° grid, two
nullable doubles. A buyer wants gear they can go and try, so `/browse` needs "within N km of here",
and a search alert saved from that page must mean the same thing. Forces:

- **Search has no aggregate** and writes nothing (ADR-0023). Every policy that can be wrong lives in
  a value object; every predicate lives in the **one fragment** that the total, the hits, every count
  and `hit()` share.
- **A searcher's position is as private as a seller's.** It ends up in a URL (history, the box's
  nginx access log) and, for an alert, in a stored row.
- **No reference data has an owner** (Constitution §4): a gazetteer would be a table, an import and
  a refresh job without a context — ADR-0039 rejected it for the same reason.
- **No index exists** on the location columns, and `/browse` is CPU-bound on the 4-core box
  (ADR-0026). A new predicate must be measured, not guessed.
- **A dropped criterion on `/browse` costs one page view; on an alert it costs every future mail**
  (ADR-0033 d.3).

## Decision

1. **The centre is two numbers in the URL (D1).** `near[lat]`, `near[lng]`, `near[km]`. Sources:
   typing (JS-free) or "Use my location" (browser geolocation, in the existing `search` controller).
   No gazetteer, no map on `/browse`, no `MapPort`. A town picker later fills the same two inputs.
2. **The centre is a grid area, snapped in Search's Domain (D2, S-21).** `Search\ValueObject\Near`
   copies `Location`'s grammar, range check (before the snap) and snap — never imports it (ADR-0019
   d.1); `NearMirrorTest` pins the grid and the snap over a 2 400-input sweep. Where `Location`
   refuses (a write), `Near` **drops** (a read): `fromRequest()` never throws. The browser snaps too,
   **before** it writes, so the precise fix never enters a URL, a log or an alert; the server snap is
   the authority.
3. **The radius comes from `Near::RADII_KM = [10, 25, 50, 100, 250]`; anything else drops the whole
   filter (D3).** No clamp, no nearest-allowed radius.
4. **"Within" is haversine between the stored area and the centre, in SQL, with the bound computed
   in PHP (D4, S-22):** `hav(Δφ) + cos φ₁ cos φ₂ hav(Δλ) ≤ sin²(km / 2R)`, `R = 6371.0088`. Comparing
   haversines, never distances, keeps `asin`/`acos` out of SQL (the law of cosines' `acos` errors on
   `1.0000000000000002`, SQLSTATE 2201F). `sin²(Δλ/2)` is periodic, so the antimeridian needs no
   special case. `IS NOT NULL` is explicit. No casts.
5. **Tolerance is stated, not compensated (D5).** Both ends are grid areas, each ≤ 3.93 km from
   what it stands for, so a distance is off by ≤ 7.9 km. The help line says "rounded to about 5 km";
   the smallest radius is 10 km.
6. **In the one fragment, never omitted (D6).** After price; no facet's own selection, so `$omit`
   never skips it. `hit()` (S-20, alert matching) gets it with no code. No new statement. The count
   of "live" stays four.
7. **`AlertCriteria` gains an optional `near`, last, absent when absent (D7, N-12).** Canonical
   `{lat: "%.2F", lng: "%.2F", km: "<int>"}`, appended after `q`, so every earlier criteria keeps its
   `toQuery()` and `key()` (Q0's literal passes; no `criteria_key` backfill). Shape only; partial or
   malformed is refused. Whether the centre is in range or the radius allowed is Search's fact — a
   forged one is dropped by Search and the alert is **Paused** ("the distance filter can no longer
   be used"). `near` is a `droppedFrom()` kind.
8. **The `search` controller gains `locate` (D8).** One `getCurrentPosition` per click, snapped with
   `Math.round(x / 0.05) * 0.05`, written `toFixed(2)`, then the existing `update()`: one request, one
   `browse` token. Nothing stored. The coordinates search on submit only. No new compiled file, so no
   new Dockerfile `ls` or `deploy.yml` fetch.
9. **Every carried link carries `near`, from one Twig variable (D9)** — `carried` in
   `browse.html.twig`. "Clear filters" carries nothing.
10. **No index, no migration; B10 measures (D10).** The clause is a seq scan with four trig calls per
    located row — the scan B1/B2 already do. A `ponytail:` in the fragment names the first step if a
    box run fails: a latitude band over a partial btree `(location_latitude) WHERE location_latitude
    IS NOT NULL` — a plain column index, never an expression index (the DBAL re-diff footgun).

## Alternatives

- **A bundled gazetteer** (GeoNames `cities15000`, a town picker) — a table and an import without
  an owner; its own slice (`search-near-town`) if typing coordinates proves too poor. Not foreclosed.
- **A map on `/browse`** (slice 3b's picker) — Leaflet and tile requests on the busiest page, and
  ADR-0038's third-map extract trigger.
- **An unsnapped centre** — a precise position in history, logs and stored alerts.
- **A free radius** (an integer input) — a clamp or a refusal to define, an unbounded plan space for
  the benchmark, and a 5 km promise the data cannot keep.
- **The spherical law of cosines / `acos`, or haversine with `asin`** — SQL domain errors on float
  noise, or a `least(1, …)` guard to remember.
- **A bounding-box prefilter** — a second definition of "near" that must handle the antimeridian,
  saving a few trig calls without an index. The `ponytail:` keeps the latitude band (antimeridian-safe)
  for when it is measured to matter.
- **Nearest first** — a second `ORDER BY` the benchmark has not measured; `search-featured-first`
  (item 7) changes ordering next, once.
- **PostGIS** — an extension, a type and an index for one predicate on 10 000 rows.

## Consequences

- `/browse`, every count, and alert matching narrow by distance from one definition.
- A **stored alert may now hold a grid-snapped position of its subscriber** — already on the erasure
  list with the row (ADR-0033).
- **Three snaps must agree**: `Location` (PHP, write), `Near` (PHP, read — pinned by
  `NearMirrorTest`) and `search_controller.js` (pinned by `SearchUiScanTest`). Change all three in one
  PR.
- `FilterRequest::parse()`, `AlertCriteria::fromQuery()`, `BrowseListings` and `SubscribeToSearch`
  take `near` with **no default** — a forgotten caller is an error, not a silently broader match.
- The nginx access log records the snapped centre with the visitor's `xff`: a 5 km cell, the same
  coarseness sellers accepted.
- **B10** is gating in the benchmark; the 250 km URL is the watch item. The roadmap item is ticked
  only after the box run is logged (Q6).

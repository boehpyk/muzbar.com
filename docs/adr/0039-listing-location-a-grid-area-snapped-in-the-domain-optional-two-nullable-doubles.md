# ADR-0039: A listing's location is a grid area — snapped in the Domain, optional, two nullable doubles

- **Status:** Accepted
- **Date:** 2026-12-12
- **Established by** the `listing-location` slice ([spec](../specs/listing-location/feature-spec.md)
  Q1–Q5; [plan](../specs/listing-location/technical-plan.md) D1–D9; owner approved 2026-12-11 every
  recommended default: Q1 grid, not gazetteer; Q2 0.05°; Q3 never required; Q4 an OSM link, zoom 12,
  no marker; Q5 the picker starts at Directory's Stockholm view) — Phase 3 item 4.
- **Amends** ADR-0007 (a *nullable* multi-part VO), ADR-0019 (L-34/L-35; a third copied type pair),
  ADR-0027 (a Stimulus writer inside a Live Component) and ADR-0038 (the picker announces its
  writes) — see the dated 2026-12-12 amendments at the foot of each.

## Context

`search-near` (item 5) and the Phase 3 gate's "local search" need to know roughly where gear is.
Directory already stores a place's exact `GeoPoint` (ADR-0036) and has a pin picker (3b). Forces:

- **A private seller's pin is often their home.** A business's address is public on purpose; a
  seller's is not. Whatever is stored, shown, logged or returned by a future API must be coarse.
- **Coarse must not be a rule an adapter remembers.** A rounding step in a controller or a template
  is one refactor from storing the real point.
- **Random jitter can be averaged away** by re-saving the same pin and watching the area move.
- **Existing listings have none.** Any rule that requires a location is a retroactivity question
  (L-13's argument, ADR-0021).
- **Doctrine cannot hydrate a null embeddable** — it builds an object of nulls (ADR-0036 d.5).
- **The listing form is a Live Component** (ADR-0027); a value written by script without an event is
  reverted by the next morph (CLAUDE.md's recorded risk for this slice).
- **Listing imports nothing from Directory** (ADR-0019 d.1).

## Decision

1. **A location is an area: the pin snapped to a 0.05° grid, in the value object's only input
   constructor (D1, L-34).** `Listing\ValueObject\Location::fromInput()` parses, range-checks
   (inclusive, **before** snapping, latitude first), then snaps with
   `round(round($d / 0.05) * 0.05, 2) + 0.0`. There is no constructor from input that keeps the pin,
   so the aggregate, the row, a log line and the public page cannot hold it. Deterministic: a grid
   point re-snaps to itself exactly, so an edit page saved unchanged never moves the area, and
   re-saving reveals nothing. A cell is ≈ 5.6 km north–south (2.8 km east–west at Stockholm); the
   stored area is within ≈ 3–4 km of the real pin. `fromStored()` (`@internal`) trusts the row like
   every hydration; an off-grid hand-written value is shown as stored and re-snapped on the next save.
2. **`round()`, never `floor()`; the outer `round(…, 2)` and `+ 0.0` are load-bearing.**
   `59.35 / 0.05` is `1186.9999…`, so `floor` moves the area one cell south on every save;
   `n * 0.05` carries float noise (`59.35000000000001`) without the outer round; `-0.01` snaps to
   `-0.0` without `+ 0.0`.
3. **`Location` copies `GeoPoint`'s grammar, not `GeoPoint` (D2).** Same pattern
   (`^-?[0-9]{1,3}(?:\.[0-9]+)?$`, `/D`, no `/u`), `MAX_INPUT_LENGTH = 32`, ASCII-space trim, ranges
   and `-0` handling; fixed-message `InvalidLocation` naming the coordinate, never echoing the input.
   A different name because a different concept — a business's exact public address there, a private
   seller's area here. The copy is pinned byte-for-byte by `PinPickerScanTest` (the one picker judges
   both forms by that grammar); each docblock names its twin.
4. **Optional and whole (D3, L-35).** `?Location`; `Location::optional()` maps a blank pair to `null`
   and refuses half a pair, naming the blank one. **No lifecycle rule reads it** — not required at
   publish, renew or revise-while-published. Deferring "required" is free: going forward it is one
   line in `assertPublishable()`, non-retroactive by construction (L-13's shape), with no data question.
5. **Revise replaces it; no default anywhere (D4).** `draft()`/`revise()` take `?Location` as a
   required parameter, assigned after every check; `DraftListing`/`ReviseListing` carry
   `latitude`/`longitude` strings with no default — a forgotten argument is a compile error, not a
   silent clear. Blank = clear, so the edit page **must** pre-fill the stored area.
6. **Persistence: two nullable `double precision` columns and a CHECK, not an embeddable (D5).**
   `Listing` holds private `?float $locationLatitude`/`$locationLongitude`, written only by
   `assignLocation()` and read only through `location(): ?Location`. A hand-added
   `chk_listing_listing_location_pair CHECK ((location_latitude IS NULL) = (location_longitude IS NULL))`
   keeps the pair whole in the row; DBAL does not introspect CHECKs, so `migration.make` never
   re-diffs it (verified). Plain columns keep `search-near` cheap: a `BETWEEN` prefilter plus
   haversine, no PostGIS, no expression index. **No index** (measured in item 5, ADR-0026 d.3);
   **no backfill** — NULL/NULL is "no location".
7. **Shown as an OSM link, read in the one statement (D7).** `findPublished()` names the two columns;
   the page prints `59.35, 18.05` (two decimals, exact for a grid value) linking to
   `https://www.openstreetmap.org/#map=12/<lat>/<lng>` — **zoom 12, no `mlat`/`mlon` marker**,
   `rel="nofollow noopener"`. No map, no tiles through the box, no name; the visitor's IP reaches OSM
   only if they click (ADR-0003 d.4 unaffected).
8. **The pin picker inside the Live Component (D8).** `setPin` dispatches a bubbling `change` on each
   input after writing it, under a `writing` flag that `sync()` checks first (a click still never
   pans); the map wrapper is `data-live-ignore`; the location fieldset sits outside the Details
   fieldset (its `aria-busy` dimming). The inputs are the state: if a morph ever reconnects the
   controller, `connect()` rebuilds the pin from them.
9. **No event, no port, no lock change (D9).** Location is ordinary listing data written inside the
   existing `holdSteady()` closures; `ListingPublished` is unchanged. No `MapPort`.

## Alternatives

- **Gazetteer (Q1 b): snap to the nearest town of a bundled GeoNames `cities15000`.** Gives a name,
  but brings ≈ 30 000 rows of reference data, CC-BY attribution, an import and a table no context of
  Constitution §4 owns (an ADR of its own), plus a nearest-town query on every save — and a rural
  seller's nearest 15 000-person town can be 40 km away. Rejected for now; it is **not foreclosed**:
  if `search-near` brings a gazetteer for its centre, a "near *town*" label can be **derived on read**
  from the stored area, with no migration of listings.
- **Random jitter.** Re-saving averages it away, and the stored value is no longer a function of the
  pin (the edit page would move the area on every save). Rejected.
- **Snap in the controller or template.** Coarseness becomes a convention one refactor can drop.
  Rejected (decision 1).
- **Import Directory's `GeoPoint`, or a shared `Coordinates` type.** Breaks ADR-0019 d.1, and the two
  owners already diverge (exact vs snapped). Rejected.
- **A `?Location` embeddable.** Doctrine hydrates a null embeddable as an object of nulls →
  `TypeError`. **A single `jsonb` or PostgreSQL `point` column** forces `search-near` onto an
  expression (DBAL re-diffs expression indexes forever) or an unmapped type. Rejected (decision 6).
- **A small Leaflet map on the public page.** A third map controller (ADR-0038's extract trigger),
  tiles fetched through the box on every listing view. Rejected (Q4).
- **Required at publish (Q3 b).** Every renew of a pre-existing listing would demand a location.
  Deferred, free to add later (decision 4).
- **Browser geolocation.** A precise pin with one less click of thought. Out of scope; revisit in
  `search-near`, where a position is a search centre, never stored.

## Consequences

- **Easy:** privacy is by construction — no reader, log or future API can leak what was never stored;
  `search-near` gets two plain columns; the public page stays one statement; the picker is reused
  unchanged on the place form.
- **Hard / to watch:**
  - **Blank = clear now covers the location.** Any new writer of a listing (the API, an import) must
    send the stored area back or clear it on purpose; the edit page's pre-fill is AC-13's guard.
  - **Every reader shows the stored columns as they are** — never re-snap, round or compute in PHP.
    Item 5 must say "within N km of the **area**" (error ≤ ~4 km).
  - **The grammar copy moves in one PR** with `GeoPoint` (the scan fails otherwise).
  - The CHECK's violation reaches PHP as a generic `DriverException` (SQLSTATE 23514); nothing in
    the application catches it, because only raw SQL can trip it.
  - A rollback of the migration drops every stored area. Deploy: migrate before or with the code.

## Amendment, 2026-12-12 — item 5's consequence discharged

Recorded by the `search-near` slice ([ADR-0040](./0040-search-near-a-snapped-centre-and-a-fixed-radius-haversine-in-the-one-fragment.md)). "Within N km" is between two **areas** — the listing's
and a centre snapped to the same grid — so it is off by ≤ 7.9 km; the smallest radius offered is
10 km and the help line says so. The gazetteer stays unadopted (a town picker would only fill the
same two inputs).

# Feature Spec: listing-location

> The *what & why*. Disposable — this dies once the feature ships and its behaviour lives in tests +
> code. Must not contradict the [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `listing-location` — Phase 3 item 4 of 11 ([roadmap](../../roadmap.md) §Phase 3)
- **Bounded context(s):** **Listing** (owns the rule and the data). No other context changes:
  Directory's `GeoPoint` is **not** imported (ADR-0019 d.1), Search reads nothing new until
  `search-near` (item 5).
- **Related PRD items:** US-1 (sell gear), PRD §"Max" scenario (a local meetup), FR-4's geo layer;
  the Phase 3 gate's "local search".
- **Status:** Approved 2026-12-11 — owner accepted the recommended default for every one of Q1–Q5
- **Date:** 2026-12-11

## Open owner questions (answer before `/implement`; each has a recommended default)

| # | Question | Options | **Recommended default** and why |
|---|---|---|---|
| Q1 | **Privacy mechanism** — how is a private seller's home kept out of the data? | (a) **Grid:** the pin is snapped to a fixed grid in the Domain before it is stored; (b) **Gazetteer:** the pin is snapped to the nearest town of a bundled GeoNames `cities15000` table (a name to show, coarse by construction) | **(a) Grid.** One value object, no dataset (≈ 30 000 rows, CC-BY attribution, an import, a table someone must own — Constitution §4 has no home for reference data, so it would be an ADR of its own), no nearest-town query. Deterministic snapping also cannot be averaged away by re-saving (random jitter can). It does **not** foreclose names: if `search-near` brings a gazetteer for its centre, a "near *town*" label can be **derived on read** from the stored area, with no migration of listings. A rural seller is also better served: a 15 000-person town can be 40 km away; a grid cell is never more than ~4 km off. |
| Q2 | **Grid size** (only if Q1 = grid) | 0.02° · **0.05°** · 0.1° | **0.05°** — a cell ≈ 5.6 km north–south × 2.8 km east–west at Stockholm's latitude (5.6 × 5.6 km at the equator); the stored area is at most ≈ 3.1 km from the real pin there (≈ 3.9 km at the equator). Coarse enough that a cell holds a district, not a street; fine enough for `search-near`'s smallest sensible radius (5 km — the PRD's own example). 0.1° halves the precision of every later radius. |
| Q3 | **Required at publish?** | (a) never required; (b) required at `publish()`/`renew()`/revise-while-published going forward (L-13's non-retroactive shape) | **(a) Never required.** Gear is also posted, and a listing without a location only drops out of `search-near` while that filter is on — the seller's own incentive. Deferring costs nothing: "required going forward" is by construction non-retroactive, so it can be added later as one line in `assertPublishable()` with no data question. Requiring it now would also make every renew of a pre-existing listing demand a location. |
| Q4 | **How is it shown on the public page?** | (a) the area's coordinates as a link to openstreetmap.org (no marker, area zoom); (b) a small embedded Leaflet map with a circle; (c) a town name (needs Q1 = gazetteer) | **(a) Link.** Directory's `/places/{id}` precedent, zero JS, no third map controller (ADR-0038's extract trigger), no tiles fetched through the box on every listing view. **No marker** (`mlat`) and **zoom 12**: an area, not a spot. The visitor's IP reaches OSM only if they click — an ordinary navigation (ADR-0003 d.4 unaffected). |
| Q5 | **Picker's starting view** when the listing has no location | Directory's (Stockholm, zoom 11) · a country-level view | **Copy Directory's** `{lat: 59.3293, lng: 18.0686, zoom: 11}`. ponytail: one literal per form, copied; a per-user or per-locale default is a later slice. |

Everything below is written for the recommended defaults. A different answer to Q1 or Q4 changes the
plan (and the ADR); Q2, Q3, Q5 change one constant or one line each.

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Pin** | The point a seller clicks or types on `/sell` or the edit page. **Precise; never stored, never shown, never logged** — it exists only in the request (and the seller's own browser). | Directory's `GeoPoint` (a business's public address, stored exactly). |
| **Location** (of a listing) | The **area** a listing is offered from: the pin snapped to the 0.05° grid (L-34). Optional (L-35). The only thing stored and shown. VO `Listing\ValueObject\Location`. | A pin; a place; an address. |
| **Grid** | Latitude and longitude each rounded to the nearest multiple of `Location::GRID_DEGREES` (0.05). Snapping a grid point again yields the same point. | Map tiles; a bounding box. |
| **No location** | Both coordinates blank on the form; `null` on the aggregate; both columns NULL. A legitimate state, forever (Q3). | An error; `0, 0` (a real point in the Gulf of Guinea). |

## User story

As a **private seller**, I want **to say roughly where my gear is, by dropping a pin on a map,**
so that **local buyers can find it — without strangers learning where I live.**

As a **buyer**, I want **to see roughly where a listing is** so that **I know whether a meetup is
practical.**

## In scope

- `Location` VO in Listing (a local copy of `GeoPoint`'s input grammar and ranges — never an import)
  that **snaps to the grid in its only constructor from input**.
- `Listing::draft()` and `revise()` take `?Location` — **required parameter, no default**; revise
  replaces it like every other field (blank = clear). `publish()`, `renew()`, `withdraw()`,
  `enquire()`, `remindToRenew()` neither read nor change it.
- `DraftListing` and `ReviseListing` gain `latitude` and `longitude` strings (no defaults) — the API
  (item 10) sets a location through these same commands.
- Two nullable `double precision` columns on `listing_listing` + a both-or-neither CHECK.
- The listing form on `/sell` and the edit page: two coordinate inputs + slice 3b's **pin picker**,
  inside the `ListingForm` Live Component. The edit page pre-fills the stored area.
- **`pin_picker_controller.js`: `setPin` dispatches a bubbling `change` on both inputs** (so the Live
  model sees a map-written value); `sync` ignores the picker's own events (no pan on click — today's
  behaviour kept on the place form too).
- The public page `/listings/{id}` shows the area as a link (Q4), from the **same one statement**.

## Non-goals (explicit — hold the line)

- **No radius filter, no distance, no "near"** on `/browse` or in alerts — `search-near` (item 5).
  No index on the new columns (item 5 measures, ADR-0026 d.3).
- **No gazetteer, no town name, no reverse or forward geocoding, no `MapPort`** (Constitution §3:
  no PHP calls a map service). No address field.
- **No map on the public listing page** and none in `/browse` results.
- **No backfill, no prompt, no sweep** for existing listings: they keep no location (not retroactive).
- **No required-at-publish rule** (Q3), and no seller-profile "default location".
- **No change to Directory's `GeoPoint`** or to the place form's behaviour beyond the event (AC-17).
- No browser geolocation ("use my position") — it would be a precise pin with one click less of
  thought; revisit with `search-near`, where the position is a search centre, never stored.

## Acceptance criteria (the Definition of Done checklist)

**The value object (Domain, no kernel)**

- [ ] **AC-1 (L-34 snap):** `Location::fromInput('59.334567', '18.071234')` holds exactly
  `59.35, 18.05`; `('-33.868', '151.209')` → `-33.85, 151.2`; `('-0.01', '-0.02')` → `0.0, 0.0`
  (never `-0.0`); `('89.99', '179.99')` → `90.0, 180.0`. No method returns the unsnapped value.
- [ ] **AC-2 (idempotent):** for every grid point in a sweep of at least 2 000 points covering
  both signs and both ranges' ends, `fromInput((string) lat, (string) lng)` equals the point —
  re-saving an edit page never moves the area.
- [ ] **AC-3 (grammar = `GeoPoint`'s, copied):** refused with `InvalidLocation` naming the
  coordinate: `1e1`, `0x1A`, `.5`, `5.`, `+57.7`, `NAN`, `INF`, `57,7`, `"57.7\0"`, `"57.7\n"`,
  non-ASCII digits, invalid UTF-8, 33 bytes. Ranges checked **before** snapping: latitude `90.01`
  and longitude `-180.01` are refused, not snapped to the edge. Latitude is reported first.
- [ ] **AC-4 (L-35 whole or nothing):** `Location::optional('', '')` and `(' ', '  ')` → `null`;
  exactly one blank → `InvalidLocation` naming the **blank** one, message "Enter both latitude and
  longitude, or leave both empty."
- [ ] **AC-5 (copy pinned):** a scan asserts `Location.php`'s decimal pattern and
  `MAX_INPUT_LENGTH` are byte-identical to `GeoPoint.php`'s (the picker judges both forms by one
  grammar); `Location.php` does not mention `App\Domain\Directory`.

**The aggregate and the handlers**

- [ ] **AC-6:** `draft()` with a location stores it; with `null` stores none. `revise()` with a new
  location replaces it, with `null` **clears** it, on a draft, a published and a withdrawn listing
  alike (no status rule).
- [ ] **AC-7:** a refused `revise()` (L-6, L-15, L-9, L-13) leaves the location unchanged.
- [ ] **AC-8 (no publish rule):** `publish()` and `renew()` succeed on a listing with no location;
  neither changes a stored one. `ListingPublished`'s payload is unchanged.
- [ ] **AC-9:** `DraftListingHandler`/`ReviseListingHandler` with `latitude`/`longitude`
  `'59.334567'`/`'18.071234'` → the committed row has `location_latitude = 59.35`,
  `location_longitude = 18.05`; with `''`/`''` both NULL. `DraftListing` and `ReviseListing`'s
  `latitude`/`longitude` parameters have **no default** (reflection).
- [ ] **AC-10:** after a `/sell` save of pin `59.334567, 18.071234`, the string `59.334567` appears
  nowhere in `SELECT row_to_json(l) FROM listing_listing l` for that row, and in no log record of
  the request (the `app` channel at any level, as `GoogleSignInPrivacyTest` scans).

**Persistence**

- [ ] **AC-11:** `listing_listing` has `location_latitude` and `location_longitude`, both
  `double precision`, nullable, and a CHECK `(location_latitude IS NULL) = (location_longitude IS NULL)`
  — a raw `UPDATE` setting one alone fails with SQLSTATE 23514. After the migration,
  `make migration.make` reports **no changes** (the CHECK is not re-diffed) and `schema:validate` passes.

**HTTP / UI**

- [ ] **AC-12 (`/sell`, JS-free):** posting `listing_form[latitude]=59.334567`,
  `[longitude]=18.071234` with valid basics → 303, row holds `59.35, 18.05`. Posting one blank,
  `1e1`, or `91` → 422 with the error on the named field, **nothing written**.
- [ ] **AC-13 (edit, the data-loss trap):** the edit page pre-fills both inputs with the stored area;
  saving the page **unchanged** keeps the location (a missing pre-fill would clear it — blank = clear).
  Clearing both inputs and saving clears it. A seller's edit of someone else's listing is still the
  same 404 (AC parity with listing-draft).
- [ ] **AC-14 (Live morph keeps it):** a `ListingForm` re-render (category change) with
  `formValues[latitude|longitude]` set returns those values in the inputs, on `/sell` and on edit;
  the morph's statement budgets (`/sell` ≤ 3, edit ≤ 5, user refresh excluded) are unchanged.
- [ ] **AC-15 (help text):** the location fieldset says the pin is rounded to about 5 km before it is
  saved and that buyers see only that area, and is marked optional.
- [ ] **AC-16 (public page):** a live listing with a location shows, inside `article.listing`,
  `<p class="listing-location">` with the area as `59.35, 18.05` linking to
  `https://www.openstreetmap.org/#map=12/59.35/18.05` (`rel="nofollow noopener"`, **no `mlat`/`mlon`**);
  a listing without one shows no location element. `findPublished()` stays **one statement**, still
  never names `seller_id` outside the ON predicate (`PublicListingTest`'s SQL scan unchanged).
  The article stays byte-identical anonymous vs signed-in.

**The pin picker inside a Live Component**

- [ ] **AC-17 (`setPin` dispatches `change`):** after writing both inputs, `setPin` dispatches
  `new Event('change', { bubbles: true })` on each; `sync()` does nothing for those events (no pan,
  no second pin). The scan in `PinPickerScanTest` asserts both, and still finds no `input` listener.
  On the place form nothing observable changes (no Live there).
- [ ] **AC-18 (morph does not destroy the map):** the map wrapper carries `data-live-ignore`
  (a template scan); the location fieldset is outside the Details fieldset.
- [ ] **AC-19 (no new asset):** no new Stimulus controller or importmap package — the picker's
  existing Dockerfile `ls` and `deploy.yml` fetch cover it (ADR-0027 d.7). Checked in review.
- [ ] **AC-20 (hand-check in Chromium, recorded in the PR):** on `/sell`: (1) click the map → both
  inputs fill with 6-decimal values, the map does not pan; (2) then change the category → the Details
  morph, the pin, the map's zoom and both inputs survive; (3) save → the edit page shows the snapped
  area and the pin there; (4) drag the pin, change category again, save → the new area is stored;
  (5) Leaflet blocked → the inputs alone work; (6) the place form: click the map → no pan, save works.

**Isolation and mutations**

- [ ] **AC-21:** `ListingIsolationTest` stays green (no `App\Domain\Directory` in Listing);
  `DirectoryIsolationTest` stays green.
- [ ] **AC-22:** every mutation (a)–(r) in the technical plan's mutation list is killed by a named test.

## Failure contract

| Condition | Expected behaviour |
|---|---|
| Exactly one coordinate blank | 422; on the blank field: "Enter both latitude and longitude, or leave both empty."; nothing written |
| Latitude not decimal or outside [-90, 90] | 422; on latitude: "Enter a latitude between -90 and 90 in decimal degrees, e.g. 57.699124."; nothing written |
| Longitude not decimal or outside [-180, 180] | 422; on longitude: "Enter a longitude between -180 and 180 in decimal degrees, e.g. 11.947380."; nothing written |
| Both wrong | Latitude's message only (parsed first, `GeoPoint`'s order) |
| Location fine, another field refused | 422 for that field; the typed coordinates re-render as typed (the seller's own pin, to them only) |
| Leaflet / tiles fail to load | Map stays hidden; the two inputs are the form (slice 3b) |
| A morph fails mid-flight (ux-live 3.8.1 wedge) | Unchanged: AC-16b's `details_for` guard; the coordinates are ordinary fields and submit as typed |
| Raw SQL writes one coordinate | SQLSTATE 23514 from the CHECK |
| A pre-existing listing (no location) is edited, published, renewed | Works as before; no location required, none invented |
| A stored value is off-grid (hand-written SQL) | Shown as stored; the next save re-snaps it (no error) |

# Technical Plan: listing-location

> The *how*. Disposable. Approved with the feature-spec before any code. Written for the
> recommended defaults of Q1–Q5 (grid 0.05°, optional, shown as an OSM link, Directory's start view).

## Decisions (D1–D9)

- **D1 — Coarse in the Domain, by construction (L-34).** The VO `Location` has **no constructor from
  a precise point that keeps it**: `fromInput()` parses, range-checks, then snaps. "The precise pin
  is never stored" is therefore not a rule some adapter must remember — the aggregate cannot hold
  anything else. Deterministic snapping (not random jitter): re-saving cannot be averaged into the
  real point, and the stored value is a pure function of the pin, so AC-2's idempotency holds.
- **D2 — `Location` is a copy of `GeoPoint`'s *grammar*, not of `GeoPoint`.** Same input pattern,
  `MAX_INPUT_LENGTH`, ranges, `-0` handling (ADR-0019 d.1: never import another context's VO). A
  **different name** because it is a different concept: a business's exact public address vs a
  private seller's area. The grammar copy is pinned by a scan (AC-5) because the one pin-picker
  judges both forms by `GeoPoint`'s pattern. The docblocks name each other.
- **D3 — Optional, and whole (L-35).** `?Location`; `Location::optional(lat, lng)` maps a blank pair
  to `null` and refuses half a pair. No publish/renew rule (Q3): `assertPublishable()` is untouched.
- **D4 — Revise replaces; no default anywhere.** `draft()`/`revise()` take `?Location` as a required
  parameter, and the two commands' `latitude`/`longitude` have no default — `ReviseListing::$attributes`'
  reason: a revise is the whole form, so a forgotten argument must be a compile error, not a silent
  clear (the API slice is the caller most likely to forget).
- **D5 — Persistence: two nullable `float` fields, not an embeddable.** Doctrine cannot hydrate a
  null embeddable (it builds an object of nulls → `TypeError`, ADR-0036 d.5's footgun), and a
  single-column custom type (jsonb, PostgreSQL `point`) would force `search-near` onto an expression
  — the DBAL re-diff footgun — or an unmapped DB type. So `Listing` holds `private ?float
  $locationLatitude, $locationLongitude` (Doctrine's, never public) and exposes only
  `location(): ?Location`. This is the honest cost of the ORM's limit, written down once (ADR-0007
  amendment) so the next nullable multi-part VO does not rediscover it. A **CHECK** keeps the pair
  whole in the row (DBAL does not introspect CHECKs, so it is not re-diffed — verified in T5).
- **D6 — `search-near` stays cheap.** Plain `location_latitude`/`location_longitude` on
  `listing_listing` are exactly what item 5's fragment needs (`BETWEEN` bbox prefilter + haversine,
  no PostGIS, no expression). No index now (ADR-0026 d.3 — measured, not guessed; directory-map's
  10 000-row seq scan ran in ≤ 7.8 ms). Item 5 must state "within N km of the **area**" — error ≤ ~4 km.
- **D7 — Shown as a link, read in the one statement.** `findPublished()` adds the two columns to its
  named select list; the template prints both to 2 decimals and links to OSM at zoom 12, no marker.
- **D8 — The pin picker inside a Live Component: dispatch `change`, ignore it in `sync`, ignore the
  map in the morph.** Resolves CLAUDE.md's recorded risk. Live's `ComponentWithFormTrait` binds every
  field by name (`data-model="norender|*"` on the form) and listens for bubbling `input`/`change` on
  the component root; a value written by `.value =` fires neither, so the model keeps the stale value
  and **the next morph writes it back over the pin**. One line fixes it: after writing both inputs,
  `setPin` dispatches `new Event('change', { bubbles: true })` on each — a committed edit, exactly
  what the browser fires when a person types and tabs away. `change`, not `input`: the scan forbids
  `'input'` in the picker (no keystroke listener), and a committed value is what the form should see.
  Because the inputs carry `change->pin-picker#sync`, `sync` must skip the picker's own dispatch
  (a `this.writing` flag set around the dispatch), or a click would pan — today's "no pan on click"
  holds on both forms. The map wrapper gets **`data-live-ignore`** so the morph never re-applies the
  server's `hidden` or strips Leaflet's DOM (Live's external-mutation tracker would probably keep
  them, but "probably" is not a guard). If a morph ever does reconnect the controller, `connect()`
  rebuilds the pin **from the inputs** — the inputs are the state, so even that is lossless.
- **D9 — No event, no port, no lock change.** Location is ordinary listing data written inside the
  existing `holdSteady()` closures; `ListingPublished` is unchanged (ids + time; a listener needing
  the area reads it, item 5's matching through `hit()`).

## Domain layer (pure PHP)

- **Aggregate `Listing` changes:**
  - Two private fields `?float $locationLatitude`, `?float $locationLongitude` (D5), both null or
    both set — kept by the only writer, `assign location` in `draft()`/`revise()`.
  - `draft(…, AttributeInput $input, ?Location $location)` — assigns. Order unchanged:
    L-2 → L-9 → assign.
  - `revise(…, AttributeInput $input, ?Location $location)` — assigns **after** every check
    (L-6 → L-15 → L-2 → L-10 → L-9 → L-17 → L-13 → assign), so a refused revise changes nothing (AC-7).
  - `location(): ?Location` — composes via `Location::fromStored()`.
  - Docblock gains **THE LOCATION CONTRACT (L-34, L-35)**.
- **Invariants (next free numbers):**
  - **L-34 — a listing's location is an area, never a pin:** both coordinates are multiples of
    `Location::GRID_DEGREES` (0.05°) within the ranges; the precise input is never stored. Owned by
    the VO (its only input constructor snaps); the aggregate can hold nothing else.
  - **L-35 — a location is optional and whole:** none, or both coordinates; a blank pair is none,
    half a pair is refused; a revise replaces it (blank clears). No lifecycle rule reads it
    (not required to publish or renew — Q3). Owned by `Location::optional()` + the aggregate's
    assignment; the CHECK is the row's backstop.
- **Value objects:** `Listing\ValueObject\Location` — `final readonly`, private ctor,
  `GRID_DEGREES = 0.05`, `MAX_INPUT_LENGTH = 32`;
  `fromInput(string, string): self` (parse with `GeoPoint`'s pattern after `trim(' ')`, range-check
  latitude then longitude **before** snapping, snap `round(round($d / GRID) * GRID, 2) + 0.0`);
  `optional(string, string): ?self` (L-35); `fromStored(float, float): self` (`@internal`,
  reconstitution for the aggregate — trusts the row, like every hydration); `latitude()`,
  `longitude()`, `equals()`. Never `floor()` (float noise: `59.35 / 0.05 = 1186.9999…`, so floor
  would move the area south on every save — mutation (d)).
- **Exception:** `Listing\Exception\InvalidLocation` (`\DomainException`), `coordinate():
  'latitude'|'longitude'`, factories `latitude()`, `longitude()`, `incomplete(coordinate)` — fixed
  messages, input never echoed (InvalidGeoPoint's shape, copied).
- **Domain events:** none new. `ListingPublished` unchanged.
- **Ports:** none new.

## Application layer

- **Commands:** `DraftListing` and `ReviseListing` gain `public string $latitude, public string
  $longitude` (raw text, `''` = blank), **no defaults** (D4). Docblock: "the API (item 10) sets a
  location through these same fields".
- **Handlers:** `DraftListingHandler`, `ReviseListingHandler` build `Location::optional($c->latitude,
  $c->longitude)` beside `Price::fromDecimal()` — **inside** the closure, before the aggregate call,
  like every other VO there — and pass it. `@throws InvalidLocation` added. Transaction boundary and
  dispatch-after-commit unchanged.
- **Idempotency:** nothing new — a replayed revise writes the same snapped value.

## Infrastructure layer

- **Persistence:** `Listing.orm.xml` gains
  `<field name="locationLatitude" column="location_latitude" type="float" nullable="true"/>` and the
  longitude twin, with a comment pointing at D5 and the CHECK. Migration (hand-checked after
  `make migration.make`): `ADD location_latitude DOUBLE PRECISION DEFAULT NULL`, `ADD
  location_longitude …`, `ADD CONSTRAINT chk_listing_listing_location_pair CHECK
  ((location_latitude IS NULL) = (location_longitude IS NULL))`. No index, no backfill.
- **Read model `DbalSellerDrafts`:** `COLUMNS` gains `location_latitude, location_longitude` (so
  `find()` pre-fills the edit page — AC-13); `findPublished()`'s select list gains `l.location_latitude,
  l.location_longitude`. `DraftRow`/`PublicRow` gain `latitude: ?float, longitude: ?float`. Still one
  statement; still no `seller_id` outside the ON predicate.
- **Form:** `ListingFormData` gains `?string $latitude, $longitude`. `ListingFormType` adds two
  `TextType` fields copied verbatim from `ServiceProviderFormType` (labels "Latitude"/"Longitude",
  `required: false`, `empty_data: ''`, `trim: false` — the VO trims ASCII spaces only, and Symfony's
  trim would launder control characters the VO must see and refuse; `attr` with `step: any`,
  `min`/`max`, `inputmode: decimal`, `data-pin-picker-target` and `data-action:
  change->pin-picker#sync`) and the same
  `finishView` `type = number`. The edit controller pre-fills them from the `find()` row as
  `(string)` of the stored float (a grid value never prints in exponent form; AC-2 makes the round
  trip exact).
- **Controller `SellController`:** both POSTs forward `latitude`/`longitude` (`?? ''`) into the
  commands; `InvalidLocation` joins the existing refusal `catch` and maps to `$e->coordinate()`
  (MyPlacesController's mapping, copied). `/sell`'s "draft without details" branch still forwards
  the location (it is not a Detail). The 404-before-handler order is unchanged.
- **Live Component `ListingForm`:** **no PHP change** — `morph()` touches only `attributes` and
  `details_for`, so the two fields ride `formValues` like `title`. AC-14 proves it.
- **Template `ListingForm.html.twig`:** after the Details fieldset, a
  `<fieldset class="listing-form-location" data-controller="pin-picker"
  data-pin-picker-default-value="{{ {lat: 59.3293, lng: 18.0686, zoom: 11}|json_encode }}">` with
  legend "Location (optional)", the help text (AC-15), `form_row(form.latitude|longitude)`, and
  `<div class="pin-picker" data-pin-picker-target="map" data-live-ignore hidden>…<div
  class="pin-picker-map"></div></div>`. It sits outside the Details fieldset so the dimming under
  `aria-busy` does not cover it. SCSS: reuse `.pin-picker`/`.pin-picker-map` from the place form;
  nothing new unless the hand-check needs a margin.
- **JS `pin_picker_controller.js`:** in `setPin`, after the two writes:
  `this.writing = true; for (const t of [this.latitudeTarget, this.longitudeTarget]) {
  t.dispatchEvent(new Event('change', { bubbles: true })); } this.writing = false;` and `sync()`
  returns first when `this.writing`. Header docblock: the contract gains "a map write is announced
  as a `change`, so a form framework (Live) sees it; `sync` ignores it". ~5 lines.
- **Public page `listing/show.html.twig`:** inside `article.listing`, after the category line:
  `{% if listing.latitude is not null %}<p class="listing-location">Area: <a
  href="https://www.openstreetmap.org/#map=12/{{ lat }}/{{ lng }}" rel="nofollow noopener">{{ lat
  }}, {{ lng }}</a> (approximate, within about 5 km)</p>{% endif %}` where `lat`/`lng` are
  `number_format(2, '.', '')`.
- **Async / schedule / external:** none. No `MapPort` (nothing in PHP calls a map service).
- **DI wiring:** none.

## Interface boundary & input contract

- **Commands** (the API's future surface too): `latitude`, `longitude` — strings, after
  `trim(' ')`: both `''` → no location; else each `^-?[0-9]{1,3}(?:\.[0-9]+)?$`, ≤ 32 bytes,
  latitude ∈ [-90, 90], longitude ∈ [-180, 180] (inclusive, on the parsed value), else
  `InvalidLocation` naming the coordinate (latitude first; the blank one for half a pair).
- **Form:** `listing_form[latitude]`, `listing_form[longitude]` on `/sell` and
  `/sell/drafts/{id}/edit`; Live `formValues` carry the same keys.
- **Read:** `PublicRow.latitude|longitude: ?float` (grid values); `DraftRow` likewise.

## Data & migrations

- `listing_listing.location_latitude`, `.location_longitude` — `double precision NULL`;
  `chk_listing_listing_location_pair`. **No index** (D6). **No backfill**: every existing row gets
  NULL/NULL, which is the "no location" state (not retroactive).
- **Backward compatibility:** additive. Old code's INSERT omits both columns (NULL/NULL passes the
  CHECK) and its flush never names them, so **migrate before or with the code** works either way,
  and a rollback of the code leaves the columns harmlessly unread. A rollback of the migration drops
  stored areas — say so in the PR.
- **Deploy notes:** standard deploy (migrations run in the release step). No `.env` change, no new
  asset guard (the picker's compiled file is already `ls`-asserted and fetched). After deploy: open a
  production listing edit page and confirm the map appears inside the form (the hand-check AC-20 (1)).

## Test plan

- **Domain unit (no kernel):** `LocationTest` (AC-1…AC-4: snap table, the 2 000-point idempotency
  sweep, the hostile-input table, ranges before snap, `-0`, half pair); `ListingTest` additions
  (AC-6…AC-8: draft/revise set, replace, clear in every status; refused revise unchanged; publish and
  renew without a location; event payload unchanged); `LocationGrammarScanTest` (AC-5, or a case in
  `PinPickerScanTest` that also reads `Location.php`).
- **Application/Integration (DAMA):** handler tests (AC-9 committed row values; reflection: no
  defaults); `ListingLocationSchemaTest` (AC-11: `information_schema` types/nullability, the CHECK
  from `pg_constraint`, a raw one-sided `UPDATE` → 23514).
- **Functional:** `SellTest`/edit tests (AC-12, AC-13 incl. "save unchanged keeps it"),
  `ListingFormComponentTest` (AC-14), `PublicListingTest` (AC-16: markup, link, no `mlat`, one
  statement, SQL scan unchanged, anonymous = signed-in), the AC-10 privacy scan.
- **Scans:** `PinPickerScanTest` (AC-17: `dispatchEvent(new Event('change', { bubbles: true }))` in
  `setPin`, the `writing` guard first in `sync`, still no `'input'`); a template scan for
  `data-live-ignore` on the listing form's map wrapper (AC-18).
- **Hand-check:** AC-20 in Chromium, recorded in the PR.
- **Performance:** none — no search change; item 5 re-runs the benchmark with a radius scenario.

## Mutation list (each must be killed by a named test — AC-22)

| # | Mutation | Killed by |
|---|---|---|
| (a) | `fromInput()` stores the parsed value without snapping | `LocationTest` snap table; AC-9 row values |
| (b) | Range checked **after** snapping (90.01 accepted as 90.0) | `LocationTest` (AC-3) |
| (c) | Snap with `floor()` instead of `round()` | `LocationTest` snap table (`59.334567` → 59.30) |
| (d) | Inner `round()` kept, outer `round(…, 2)` dropped (float noise stored, `59.35000000000001`) | `LocationTest` exact `assertSame`; AC-2 sweep |
| (e) | `+ 0.0` dropped (`-0.0` stored and shown as `-0`) | `LocationTest` (`-0.01` case, `assertSame('0', (string)…)`) |
| (f) | Half a pair → `null` instead of refused | `LocationTest` (AC-4); AC-12 422 |
| (g) | Grammar relaxed (`is_numeric`, or `/u`, or no `/D`) | `LocationTest` hostile table; AC-5 scan |
| (h) | `revise()` keeps the old location when given `null` ("keep on blank") | `ListingTest` clear case; AC-13 clear |
| (i) | `revise()` assigns the location before the checks | `ListingTest` (AC-7) |
| (j) | `assertPublishable()` requires a location | `ListingTest` (AC-8); publish handler test |
| (k) | A default `= ''` on a command's `latitude`/`longitude` | reflection test (AC-9) |
| (l) | Edit page does not pre-fill (or `find()` omits the columns) | AC-13 "save unchanged keeps it" |
| (m) | `findPublished()` omits the columns / template drops the line | `PublicListingTest` (AC-16) |
| (n) | OSM link carries `mlat`/`mlon` or zoom 17 | `PublicListingTest` (AC-16) |
| (o) | `setPin` dispatches no `change` | `PinPickerScanTest` (AC-17); hand-check AC-20 (2) |
| (p) | `sync` lacks the `writing` guard (a click pans) | `PinPickerScanTest` (AC-17); hand-check AC-20 (1)/(6) |
| (q) | `data-live-ignore` removed from the map wrapper | template scan (AC-18) |
| (r) | CHECK dropped from the migration | `ListingLocationSchemaTest` (AC-11) |

## ADR

- **New: ADR-0039 — "A listing's location is a grid area: snapped in the Domain, optional, two
  nullable doubles."** Records D1 (grid, deterministic, vs gazetteer and jitter), D2 (copy of the
  grammar under a different name), D3 (optional — Q3, and why deferring "required" is free), D5
  (no nullable embeddables → two nullable fields + a CHECK), D7 (an OSM link, no map, no name), and
  that a town label can later be derived on read.
- **Amendments:** ADR-0007 (a *nullable* multi-part VO: two nullable fields composed by a getter,
  plus a CHECK); ADR-0038 (the picker announces map writes as `change`, `sync` ignores them, the map
  wrapper is `data-live-ignore` inside a Live Component — and the place form's behaviour is
  unchanged); ADR-0027 (a Stimulus controller inside a Live Component writes through events, never
  around the model); ADR-0019 (L-34/L-35 join Listing's invariant list; a third copied-not-shared
  type pair, `Location`/`GeoPoint`).

## Risks / open questions

- **Q1–Q5** in the feature spec — a "gazetteer" answer to Q1 replaces D1/D2/D5/D7 and adds a
  reference-data ADR; reopen the plan rather than patching it.
- **Live's handling of a dispatched `change` on a `type=number` input** — `isNumericalInputElement`
  applies min/max only with modifiers we do not set; the hand-check AC-20 (2) is the proof.
- **A number input and a 6-decimal value**: `step="any"` (copied) keeps the browser from flagging
  `59.334567` as invalid; without it a JS-on submit would be blocked client-side.
- **CLAUDE.md watch items touched:** "blank = clear" now covers the location (AC-13 is its guard);
  every new public reader that shows a listing's location must read the columns, never re-snap or
  compute in PHP; item 5 adds its predicate to `PostgresSearch`'s one fragment.

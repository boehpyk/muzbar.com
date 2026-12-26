# ADR-0038: Directory map — OSM raster tiles through an nginx cache that forwards no client header; no `MapPort`; the viewport clamps; `/places` is the component

- **Status:** Accepted
- **Date:** 2026-12-10
- **Established by** the `directory-map` slice ([spec](../specs/directory-map/feature-spec.md)
  Q1–Q10; [plan](../specs/directory-map/technical-plan.md) D1–D12; owner approved 2026-12-10:
  Q3 = Stockholm 59.3293, 18.0686, zoom 11; Q10 = the tile contact via `TILE_PROXY_CONTACT` in the
  box `.env`; the rest as recommended) — Phase 3 item 3.
- **Applies** [ADR-0028](./0028-search-page-enhanced-by-re-requesting-itself-the-url-is-the-state.md)
  decision 6 (a page whose whole state is its URL re-requests itself) a second time, and
  [ADR-0027](./0027-symfony-ux-under-assetmapper-live-component-renders-controller-writes.md)
  decision 7 (every importmap package and app controller gets an image `ls` and a deploy fetch).
- **Amends** ADR-0003, ADR-0026, ADR-0027, ADR-0028 and ADR-0036 — see the dated 2026-12-10
  amendments at the foot of each. **Constitution §3** *Maps* row changed (decision 2).

## Context

PRD US-3 (*"find my physical location via map searches"*), FR-4 (*"display map markers using
geospatial coordinates"*) and §6 (*"map cards … swipe through local studios … the map centers
dynamically on their selected pin"*). `ServiceProvider` already stores a `GeoPoint` as two doubles
(ADR-0036 d.5). Forces:

- **A map needs tiles from somewhere**, and every option has a cost: a third party seeing visitors,
  a key and a quota, or a data extract to host.
- **ADR-0003's 2026-11-26 amendment, d.4**, justifies having no consent banner on *"no third party
  receives data"*. A browser fetching tiles from a tile server breaks that premise.
- **Constitution §3/§4.3 predict a `MapPort`.** The roadmap calls such ports predictions: a slice
  creates one only if something inside calls it.
- **`/browse` already has the shape for a URL-only page** (ADR-0028): one route, one response, one
  limiter token. The map is a new twist: it must survive every swap.
- **The box is one IP, CPU-bound** (ADR-0026). A public read is rate-limited before any statement.

## Decision

1. **Tiles: an nginx `proxy_cache` of OSM raster tiles at `/tiles/{z}/{x}/{y}.png` (plan D1,
   option D).**

   | Option | Third party sees the visitor? | New deps | Infra | Coverage | Failure |
   |---|---|---|---|---|---|
   | A. Browser → `tile.openstreetmap.org` | **Yes**: IP, UA, Referer, to OSMF (UK). ADR-0003 d.4 broken; the privacy policy must name OSMF | Leaflet | none | world | OSMF blocks a *site* by Referer; no SLA |
   | B. Keyed provider free tier | **Yes**, a commercial party, plus a key in the page | Leaflet | sign-up, key in `.env` | world | quota cliff, then blank |
   | C. Self-hosted PMTiles (nginx Range) | No | Leaflet + `pmtiles` + `protomaps-leaflet` (maintenance mode) or MapLibre GL | an extract on a volume, refreshed by hand, sized against the box | the extract's region only | none external |
   | **D. nginx `proxy_cache` of OSM raster** *(chosen)* | **No**: OSMF sees the box's IP, our UA and Referer `https://muzbar.com/` | Leaflet | one `location` + `proxy_cache_path` in both nginx confs | world | OSMF blocks the box; stale cache serves; the list works; C is the exit |

   - **`proxy_pass_request_headers off`.** No client header reaches OSMF. nginx's default forwards
     them all: the session cookie, `Accept-Language`, and the `X-Forwarded-For` Traefik adds (the
     visitor's IP). Only `Host`, an explicit `User-Agent` and `Referer` are set toward the upstream.
     This keeps ADR-0003 d.4 true **by construction**, not by policy.
   - **OSMF tile usage policy conditions** (its §3/§5, read 2026-12-10), each met in config: a clear,
     contactable User-Agent (never nginx's generic one); honour cache headers or cache ≥ 7 days
     (`proxy_cache_valid 200 7d`); do not strip or blank the Referer (`Referer:
     https://muzbar.com/`); no pre-seeding or bulk download (we fetch only what browsers ask for).
     Attribution *"© OpenStreetMap contributors"*, linked to
     `https://www.openstreetmap.org/copyright`, visible bottom-right (Leaflet's attribution control).
     The policy *"generally does not recommend"* proxies but allows them on these terms.
   - **The User-Agent is** `muzbar.com tile cache (+https://muzbar.com/; ${TILE_PROXY_CONTACT})`.
     The contact (the owner's address) is **not committed**: `TILE_PROXY_CONTACT` lives in the box
     `.env`, nginx substitutes it at start through its `templates/` envsubst, and `deploy.yml` fails
     when it is empty — tiles never ship without a contact.
   - Only `z` 0–19 and `x`/`y` of at most six digits match (an anchored regex); anything else falls
     through to Symfony's 404. Stale tiles are served on upstream error, timeout or 5xx
     (`proxy_cache_use_stale`), with `proxy_cache_lock on`. The cache lives in the container and is
     lost on recreate, which is fine for a cache. `X-Cache-Status` shows hits.
   - Leaflet is downloaded at image build (`importmap:install`) and served from our domain: no CDN
     third party either.

2. **No `MapPort`, so no Application layer (plan D2).** A port exists so the **inside can reach the
   outside** (`identity-password-changed-notification`'s lesson). Here nothing inside calls a map
   vendor: the browser asks nginx for images. The swappable part is one URL template in the
   controller and one nginx `location`. The list read follows ADR-0036 d.11's shape: controller →
   `DbalPlaces`, a read model with no port and no handler (Search has a handler only because
   ADR-0002 put a `SearchPort` there). Constitution §3's *Maps* row now reads *"Leaflet + OSM raster
   tiles through an nginx cache (ADR-0038); no `MapPort` until PHP calls a map service
   (geocoding)"*. The trigger for a port is exactly that: a PHP caller.

3. **The viewport is a Domain value object, `BoundingBox`, and it clamps (plan D3).** One door,
   `fromQuery(string): ?self`; **null** means "no viewport" (drop, never throw — a read's answer to
   a bad URL is the unfiltered page, S-5's shape).
   - **D-19 (grammar, then clamp):** exactly four comma-separated parts, `west,south,east,north`
     (Leaflet's `toBBoxString()` order, also OGC's). Each part, after `trim(' ')`, matches
     **`GeoPoint`'s grammar, copied** (`/^-?[0-9]{1,3}(?:\.[0-9]+)?$/D`, ≤ 32 bytes, no `/u`) — not
     reused, because `GeoPoint::parse()` is private and refuses out-of-range values. Then values are
     **clamped** to the planet (lat [-90, 90], lng [-180, 180]), rounded to 6 dp, `+ 0.0`.
   - **D-20 (no crossing):** after clamping, `west ≤ east` and `south ≤ north`, else null. The map
     cannot ask for a crossing box (`noWrap`, `maxBounds` = the world, `maxBoundsViscosity: 1`); a
     hand-made one is dropped, never reinterpreted.
   - **Why clamping is safe here when S-12 forbids it on `/browse`.** The rule is one: *a read must
     never hide a stored row.* S-12 forbids clamping a range to `NumberRules` because those bounds
     can **narrow** after values are stored, and the clamp would then hide them. The planet's edges
     cannot narrow, and every stored `GeoPoint` lies inside them (refused on write otherwise), so a
     clamped viewport selects exactly what the unclamped one would. Same rule, opposite mechanics.
   - No maximum area: the read is paged and counted in one statement, so a world viewport costs
     what the unboxed list costs; the limiter bounds the rate.

4. **`/places` is the component (plan D5).** `GET /places` (`app_places`, `PlacesController`):
   **one route, one response, one statement, one limiter token.**
   - The `places` limiter is consumed per `getClientIp()` **before any statement** (429 +
     `Retry-After`).
   - The query is read **once** with `->all()`; `kind`, `bbox` and `page` are each dropped when
     malformed, array-shaped or out of range (page 1…50) — never refused.
   - The one statement (`DbalPlaces::published()`) names its columns, filters `status =
     'published'` in SQL, never selects `owner_id`, a handle, `rooms` or `description`, binds the
     bounds, and counts with `COUNT(*) OVER ()`. D-21 (in view, edges inclusive) and D-22 (order
     `published_at DESC, id DESC`) are ADR-0036's, amended.
   - No fragment, no JSON, no header-dependent branch: a navigation and the controller's `fetch` get
     the same bytes.

5. **The map lives outside `<main>` (plan D6).** The page is a wrapper
   `div[data-controller="places-map"]` holding, in order, a `role="status"` line, the (hidden) map
   container, and `main.places-index`. The controller swaps `main` only, so Leaflet's instance, the
   map and the status line persist. The cards **are** the JS-free list; the pins are the cards' own
   `data-lat`/`data-lng`, redrawn after each swap. Card ids are meaning-derived
   (`place-card-<uuid>`).

6. **The `places-map` controller (plan D7)** is lazy (`stimulusFetch: 'lazy'`) and copies
   `search`'s request policy, not its code.
   - **A user's pan or zoom** (`moveend`, 400 ms trailing, `AbortController` supersedes) re-requests
     `/places?kind=…&bbox=…` and **`replaceState`s** the response's `data-places-url`. A kind change
     or a pager click **`pushState`s**. 429 → the status line says when to retry and the page stays;
     anything else → `location.assign(url)` (ADR-0028 d.5).
   - **Programmatic moves never fetch.** A `quiet` flag is set before `fitBounds`/`panTo` and cleared
     by the `moveend` it causes, so selecting a card or swiping the strip never changes the list
     under the visitor.
   - **Pins are `L.divIcon`, never `L.Icon.Default`** — the default icon's image URLs are resolved
     from the CSS's location and 404 under AssetMapper.
   - No `input` listener. Swipeable cards are CSS scroll-snap under 40rem, not a library.

## Alternatives

- **A. The browser fetches `tile.openstreetmap.org` directly.** Zero infra, but every visitor's IP,
  User-Agent and Referer go to OSMF: ADR-0003 d.4's premise breaks and the privacy policy must name
  OSMF (that item reopens). OSMF can also block the site by Referer without notice. Rejected.
- **B. A keyed provider's free tier** (MapTiler, Stadia, Thunderforest). The same leak to a
  commercial party, a key in page source, a sign-up and a quota cliff that turns maps blank.
  Rejected.
- **C. Self-hosted PMTiles.** No third party at all, but two more JS dependencies (one in
  maintenance mode) or MapLibre GL, a region extract to size against the box and refresh by hand,
  and a blank map outside the extract. Rejected **for now**: it is the exit if OSMF ever blocks the
  box.
- **A `MapPort`.** An interface no PHP calls. Rejected (decision 2).
- **Refuse out-of-range viewports.** Leaflet's bounds exceed ±180 at low zoom on wide screens, so a
  refusal would drop the viewport for an ordinary zoomed-out visitor. Rejected (decision 3).
- **A fragment or JSON endpoint for the map, or a second pin set beyond the page's 20.** A second
  rendering path and a second statement (ADR-0028 d.6). Rejected; pins = cards.

## Consequences

- **Easy:** the list is the feature and needs no JS; the map is an enhancement that can fail without
  taking anything else down. Changing the tile source is one nginx `location` and one URL template.
  Item 3b (`directory-pin-picker`) and item 4 reuse Leaflet and the tiles; item 5's radius starts
  from D-21's fragment.
- **Hard / to watch:**
  - **One IP for every map.** If OSMF blocks the box, every map goes grey at once. Cached tiles keep
    serving stale, pins and the list keep working, and there is no health probe (it would fetch a
    tile every few seconds). The deploy check fetches `/tiles/0/0/0.png`. The exit is PMTiles
    (option C).
  - **Open relay.** Anyone can fetch OSM tiles through our IP; it is our IP's reputation at stake.
    `ponytail:` no per-visitor tile limit — the upgrade is Traefik's `rateLimit` middleware on
    `/tiles` keyed on the client IP (nginx cannot key on it without `realip`, which is forbidden).
  - **Never remove `proxy_pass_request_headers off`** and never add `X-Forwarded-*`, `Forwarded`,
    `X-Real-IP` or `Cookie` toward the upstream: the visitor's IP and session would leave the box.
    `TileCacheConfigTest` (AC-21) guards it.
  - **No `tile.openstreetmap.org` in any template or asset** — that is option A by accident.
  - **20 pins per page**: a dense viewport looks sparse; the count line says how many there are.
    Trigger to revisit: a city viewport routinely holds more than 20 places.
  - **`replaceState` and Umami**: an unchanged path adds no page view — checked with the real
    tracker (AC-20(9), amendment 2026-12-11). If an Umami upgrade starts counting it, pans stop
    updating the URL.
  - Leaflet's three compiled files exist in prod only because the image builds them (ADR-0027
    amendment).

### Measured (T13)

`EXPLAIN (ANALYZE, BUFFERS)` of `DbalPlaces::published()`'s exact statement on the dev box
(2026-12-11, PostgreSQL 16, `muzbar_test`, inside a rolled-back transaction): 10 000 rows, 9 500
published (5 % drafts), points uniform over Sweden's bounding box, with 10 % clustered in the
Gothenburg viewport. Threshold 20 ms (plan D9).

| Case | Plan | Execution |
|---|---|---|
| (i) unboxed, page 1 | Seq Scan, WindowAgg, top-N heapsort, 196 buffers | 7.8 ms |
| (ii) Gothenburg viewport + `kind=studio` (167 rows in view) | Seq Scan, same shape | 1.4 ms |
| (iii) world viewport | Seq Scan, same shape | 7.6 ms |

No case exceeds 20 ms (the worst is the unboxed page, which must count and sort every published
row for `COUNT(*) OVER ()`). **No index and no migration** were added: a partial `latitude` btree
would not help (i) or (iii), which select nearly every row. Revisit when a place count in the tens of
thousands makes (i) approach the threshold.

## Amendment (2026-12-11, `/verify`)

Four config lines in the tile `location`, from the review's MINORs, each pinned by
`TileCacheConfigTest`:

- **`proxy_cache_key "tiles/$1/$2/$3"`.** nginx's default key is `$scheme$proxy_host$request_uri`,
  and `$request_uri` carries the query string: `/tiles/0/0/0.png?r=<random>` was a MISS forwarded to
  OSM on every request, so anyone could turn the cache into a pass-through and spend the box's
  standing with OSMF (the risk this ADR names). The key is now the captures only.
- **`proxy_cache_valid 400 404 1h`.** x/y are bounded by six digits, not by 2^z; OSM answers an
  out-of-range tile with a **400** (measured; not the 404 assumed), which is now cached too.
- **`proxy_ssl_verify on`** with `/etc/ssl/certs/ca-certificates.crt` (in `nginx:1.27-alpine`).
  nginx's default is not to verify, so a MITM on the box→OSM path could have served tiles to every
  visitor and read the contact address.
- **`limit_except GET { deny all; }`** (HEAD is implied). Request bodies were still forwarded, so a
  client POST reached OSM as a POST.

The controller also changed: the first view and `popstate` read the viewport from
`main[data-places-url]` (the server's canonical form), not `location.href`, and pans send
`toFixed(6)` bounds instead of `toBBoxString()` (whose `5e-7` the grammar refuses). AC-20(9) is
answered: with the real Umami tracker and `data-exclude-search`, `replaceState` on a pan adds no page
view (1 on load, still 1 after two pans), so pans keep updating the URL.

## Amendment (2026-12-11, directory-pin-picker)

A **second Leaflet consumer**: the `pin-picker` controller on the owner's place form
(`/my-places/new`, `/my-places/{id}/edit`). It follows this ADR unchanged — tiles only from the
`/tiles` cache, the same attribution, `noWrap` + world `maxBounds`, pins are `L.divIcon` — and adds no
data flow: owners' browsers talk only to muzbar.com, and the picker makes no request but tiles.

- **Copied, not shared.** `TILES`, `ATTRIBUTION`, the map options and the `divIcon` are copied from
  `places_map_controller.js`; a shared module would be a third compiled asset needing its own `ls`
  and fetch (ADR-0027 d.7) to guard about ten lines. Extract one when a third map controller appears.
- **Fixed-point writes, for the bbox's reason.** The picker writes `toFixed(6)` of a `wrap()`ped
  point into the two coordinate inputs; `String(0.0000005)` is `5e-7`, which `GeoPoint` refuses.
- **The map suggests; the form decides.** The picker never posts, fetches or submits; the form POST
  stays the only write path and `GeoPoint::fromInput()` the only parser. Its "valid pair" test is
  `GeoPoint`'s grammar copied for display, pinned by `PinPickerScanTest`.

## Amendment (2026-12-12, listing-location)

The picker's **second form**: `/sell` and the listing edit page, inside the `ListingForm` Live
Component ([ADR-0039](./0039-listing-location-a-grid-area-snapped-in-the-domain-optional-two-nullable-doubles.md) decision 8; ADR-0027's 2026-12-12 amendment).

- **A map write is now announced:** after writing both inputs, `setPin` dispatches a bubbling
  `change` on each, under a `writing` flag that `sync()` checks first, so a click still never pans.
  It still never posts, fetches or submits — an event is not a write; Live's model and the POST
  still decide.
- **The map wrapper is `data-live-ignore`** on the listing form. The place form has no Live, so
  nothing observable changes there (hand-checked: a click still does not pan, and the place still
  saves the exact point — Directory does not snap).
- The listing form's start view is copied from the place form (Stockholm, zoom 11). The public listing
  page gets **no map** — an OSM link (ADR-0039 decision 7) — so this is still two map controllers and
  the extract trigger is not met.

## Amendment (2026-12-26, place-photos)

**Each card of `/places` shows the place's cover.** The map and its pins show no picture, and
`places_map_controller.js` does not change. Decision 4 holds: still one statement, which still never selects
`owner_id`, a handle, `rooms` or `description`.

**`photos` is read by a subselect, never in the outer select list:**
`(SELECT c.photos FROM directory_service_provider c WHERE c.id = p.id) AS photos`. `COUNT(*) OVER ()` keeps every
matching row, with every selected column, and with photos in it that spills to disk. The subselect runs after the
sort, by primary key, for every row up to `OFFSET` + 20: 20 times on page 1, 1 000 on page 50 (`MAX_PAGE`). It reads
only rows that the `WHERE status = 'published'` has returned.

Measured while planning (2026-12-26, dev box, PostgreSQL 16, a temporary table in a rolled-back transaction, 10 000
places of 10 photos, 968 bytes each, `work_mem` 4 MB). The threshold is still 20 ms:

| Statement | Execution | Temp blocks |
|---|---|---|
| Without photos (before this slice) | 12.5 ms | 0 |
| `photos` in the select list | 27.6–30.0 ms | 1 221 written |
| `photos->0` in the select list | 25.4–31.3 ms | 1 221 written |
| The subselect | **11.2–11.3 ms** | 0 |

**The statement as shipped** (AC-16; 2026-12-26, same data in a temporary table, 300-character descriptions, seven runs per
variant, other work running on the machine):

| Statement | Execution | Temp blocks |
|---|---|---|
| Without photos | 14.5–16.2 ms | 0 |
| **The subselect (shipped)** | **14.7–16.2 ms, one run 25.3 ms** | 0 |
| `photos` in the select list | 30.2–32.6 ms | 1 305 written |

The covers cost nothing measurable. The margin to 20 ms is the scan of 10 000 rows, not the photos.

**The last page costs the same** (same day and data shape, seven runs each, an idler machine): page 1 took 11.1–12.9 ms
and page 50 took 12.2–13.2 ms, no temp blocks. Measure again before raising `MAX_PAGE`.

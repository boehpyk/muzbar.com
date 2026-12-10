# Feature Spec: directory-map

> The *what & why*. Disposable: it dies once the feature ships and its behaviour lives in tests +
> code. Make it **executable** (measurable, enumerated), not pretty. Must not contradict the
> [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `directory-map`, Phase 3 item **3 of 11**. It builds on `directory-provider-profile`
  (item 1: `ServiceProvider`, `GeoPoint`, `kind`) and does **not** read rooms (item 2).
  **Proposed split (Q1):** the **pin picker** on the place form moves to a new item **3b
  `directory-pin-picker`**. It reuses this slice's Leaflet and tiles and lands before
  `listing-location` (4), which needs the picker too.
- **Bounded context(s):** **`Directory` only.** One new Domain value object (`BoundingBox`), one new
  read on the existing read model (`DbalPlaces`), one public page `/places`, one Stimulus
  controller, one importmap package (Leaflet), one nginx location (the tile cache).
  **No aggregate change, no Application code, no event, no port, no migration** (unless T13's
  measurement asks for an index, see plan D9). Listing, Catalog, Search, Identity and Notification
  are not changed.
- **Related PRD items:** US-3 (*"so that local musicians can find my physical location via map
  searches"*), FR-4 (*"fetch and display map markers using geospatial coordinates"*), §6 UI/UX
  (*"map cards that allow users to swipe through local studios smoothly while the map centers
  dynamically on their selected pin"*), §3 Guest (*"viewing localized directory maps"*), §7's story
  (*"jumps over to the platform's local map view"*).
- **Governing ADRs:** [ADR-0036](../../adr/0036-directory-context-service-provider-copied-lifecycle-geopoint-two-doubles-tick-guarded-by-version.md)
  (D-10 public iff published, D-12 never `owner_id`, `GeoPoint`'s grammar. **Amended**: D-19…D-22,
  a second public reader). [ADR-0028](../../adr/0028-search-page-enhanced-by-re-requesting-itself-the-url-is-the-state.md)
  d.6 (*a page whose whole state is its URL re-requests itself*; **applied a second time**, amended).
  [ADR-0027](../../adr/0027-symfony-ux-under-assetmapper-live-component-renders-controller-writes.md)
  d.7 + amendment (every importmap package and app controller gets a Dockerfile `ls` and a
  `deploy.yml` fetch; amended). [ADR-0026](../../adr/0026-search-latency-proven-on-a-seeded-benchmark-database-on-the-box.md)
  Q7 (rate-limit a public read before any statement). [ADR-0003](../../adr/0003-infra-single-vds-compose-traefik.md)
  2026-11-26 amendment d.4 (*"no third party receives data"*: **kept** by the recommended tile
  option, re-read in ADR-0038). Constitution §3 *Maps* row and §4.3 `MapPort` (see plan D2).
  **ADR-0038** is new (task T0): the tile source.
- **Status:** Approved by owner 2026-12-10 (Q3 Stockholm, Q10 contact via env; Q1–Q2, Q4–Q9 as recommended)
- **Date:** 2026-12-10

> **What this slice teaches, beyond the feature.**
>
> 1. **A read rule is not a write rule, from the other side.** `GeoPoint` *refuses* latitude 91 on
>    a write. The viewport *clamps* it on a read. S-12 forbids clamping a read to a **write bound
>    that can narrow** (that would hide stored rows). The planet's edges cannot narrow, and every
>    stored point lies inside them. So clamping a viewport to the planet hides nothing. The rule is
>    the same: *a read must never hide a stored row*. Here it gives the opposite mechanics.
> 2. **A port names an inside caller, and there is none.** The Constitution predicts a `MapPort`.
>    The browser asks nginx for tiles, and no PHP ever talks to a map vendor. A port here would be
>    an interface with no caller: the roadmap's "predictions" note, answered a second time
>    (ADR-0036 answered it first, for the profile).
> 3. **The page is the component, again, with one twist.** The map must survive every swap, so it
>    lives **outside** the swapped `<main>`. That puts it in the same place as `/browse`'s status
>    line, for a different reason. The cards are the JS-free list. The pins are the cards' own
>    coordinates. One route, one response, one statement, one limiter token.
> 4. **Privacy can be a proxy line.** Every visitor's IP would reach a third party if the browser
>    fetched OSM tiles itself. A caching proxy that forwards **no** client header
>    (`proxy_pass_request_headers off`) keeps ADR-0003's "no third party receives data" true by
>    construction. Forwarding the defaults would have sent the session cookie and `X-Forwarded-For`
>    to OSM.

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Places page** | `GET /places`: the public directory. A paged list of published places, newest first, with a kind filter. With JS, a map sits above it, and the list becomes the cards. | `/places/{id}` (one place's page); `/my-places` (the owner's) |
| **Viewport** (`BoundingBox`) | The rectangle of the map the visitor is looking at: `west,south,east,north` in decimal degrees, the `bbox` query parameter. It never crosses the antimeridian (D-20). | a radius / "near" (`search-near`, item 5); a `GeoPoint` |
| **In view** | A published place whose point lies inside the viewport, **edges included** (D-21). | "nearby" (no distance here) |
| **Pin** | A place's marker on the map, drawn from its card's coordinates. There is one pin per card on the current page. | a pin *picker* (item 3b) |
| **Card** | One place in the list: name (linked to its page), kind, address. On a narrow screen the cards form a horizontal strip you can swipe. | a listing card |
| **Selected** | The one card (and its pin) the visitor last tapped, or the card snapped to the centre of the strip. The map pans to it. | the filter |
| **Kind filter** | `kind=studio|rehearsal_space|shop`: one kind, or all when absent. | Catalog categories |
| **Tile cache** | nginx's `location /tiles/`: OSM raster tiles fetched by the box and cached, so the visitor's browser only ever talks to muzbar.com (ADR-0038, recommended option). | a tile server we render ourselves |

## User story

As a **musician** (signed in or not), I want **to see the studios, rehearsal spaces and shops on a
map of the area I am looking at, swipe through their cards and see each one's pin**, so that **I can
find a place near me and open its page**.

As a **visitor without JavaScript** (or with a failed map), I want **the same places as a paged
list with the same kind filter**, so that **the directory never depends on the map working**.

## In scope

- **`GET /places`**, public and anonymous: the heading *"Places"*, a kind `<select>` (*All kinds*,
  Studio, Rehearsal space, Shop) with a **Show** button, a line *"N places"* (or *"N places in
  the map area"* when a viewport is set, with a **Show all places** link that drops `bbox`), an
  `<ol>` of cards (20 per page, newest published first), and a pager (*Newer* / *Older*,
  `page=2…`). A nav link **Places** in the public layout.
- **The JS-free list is the whole feature without JS.** A shared URL with `bbox` renders the
  in-view list without a map.
- **The map (JS):** a lazy Stimulus controller `places-map` loads Leaflet and draws one pin per card
  on a tile layer from `/tiles/{z}/{x}/{y}.png`, with visible attribution *"© OpenStreetMap
  contributors"* linked to `https://www.openstreetmap.org/copyright`. Initial view: the URL's
  viewport if one is set. Otherwise it fits the page's pins (at most zoom 14). With no places it
  uses the default centre (Q3).
- **Viewport → list:** when the visitor pans or zooms (400 ms quiet), the controller re-requests
  `/places?kind=…&bbox=…` (page 1) and swaps `<main>`. Pins are redrawn from the new cards, and the
  URL is `replaceState`d to the response's surviving query. A kind change or a pager click is
  re-requested and `pushState`d (ADR-0028's rule). A newer request aborts the one in flight.
- **Cards ↔ pins:** tapping a card's **Show on map** button, or (narrow screens) swiping a card to
  the centre of the strip, selects it and pans the map to its pin. Tapping a pin selects its card and
  scrolls the card into view. **Programmatic moves never re-request** (the list must not change
  under the visitor's swipe).
- **Tile delivery** per ADR-0038 (recommended: nginx caching proxy of OSM raster tiles that
  forwards no client header).
- **Rate limit** `places`: 60 requests a minute per client IP (Q5), consumed **before any
  statement**. The env var `PLACES_RATE_LIMIT` is raised in the test env.
- **Build guards:** Dockerfile `ls` lines for Leaflet's JS and CSS and for the compiled
  `places_map_controller`. `deploy.yml` fetches all three and `/tiles/0/0/0.png`.

## Non-goals (explicit, hold the line)

- **No pin picker** on the place form: item **3b** (Q1). Coordinates stay typed numbers on
  `/my-places`.
- **No distance, radius, "near me", geolocation or geocoding** (`search-near`, item 5, and the
  roadmap's "no runtime geocoding" lean). There is no address search box.
- **No clustering and no pins beyond the current page** (Q4). If a viewport holds more than 20
  places, the visitor zooms in or pages. There is a `ponytail:` on the ceiling.
- **No antimeridian crossing** (D-20). The map does not wrap. A hand-made `bbox` with
  `west > east` is dropped.
- **No rooms, prices, handles or description on the cards.** Name, kind and address only. The
  place's page has the rest.
- **No featured ordering** (Billing item 8 puts paid places first later).
- **No Live Component, no fragment or JSON endpoint, no `X-Requested-With` branch** (ADR-0028 d.2/d.6).
- **No PMTiles, no vector tiles, no tile rendering of our own** in this slice (ADR-0038 records
  them as the upgrade path).
- **No `MapPort`** (plan D2). **No Application layer, no domain event, no aggregate change.**
- **No index or migration unless T13 measures a need** (plan D9).
- **No map on `/places/{id}`.** The existing "Open in OpenStreetMap" link stays as it is.

## Acceptance criteria (the Definition of Done checklist)

Fixture (unless stated): published places **Sound Garage** (studio, Gothenburg 57.7089, 11.9746),
**Rock Bunker** (rehearsal space, Gothenburg 57.6900, 11.9500), **Fret Shop** (shop, Stockholm
59.3293, 18.0686), a **draft** *Hidden Draft* in Gothenburg and a **withdrawn** *Gone Studio* in
Gothenburg. Every place's `published_at` is distinct and known. The Gothenburg viewport
**G** = `bbox=11.9,57.6,12.1,57.8`.

### Viewport value object (Domain unit, no kernel): D-19, D-20

- [ ] **AC-1 (grammar)** — `BoundingBox::fromQuery('11.9,57.6,12.1,57.8')` gives west 11.9,
      south 57.6, east 12.1, north 57.8. Accepted: ASCII spaces around each value
      (`' 11.9 ,57.6,12.1,57.8'`), negative values, integers (`-10,-5,10,5`). Values are rounded
      to 6 decimals, and `-0` becomes `0`. **Null** (no viewport, never an exception) for: fewer or
      more than 4 parts, an empty part, `1e1`, `0x1A`, `.5`, `5.`, `+5`, `NAN`, `INF`, a decimal
      comma, a part over 32 bytes, non-ASCII digits (`١١`), `"11.9\n,…"`, `"…,57.8\0"`, invalid
      UTF-8, and a 4-digit integer part (`1000`).
- [ ] **AC-2 (clamp, D-19)** — out-of-range values are **clamped**, never refused: `-200,-95,200,95`
      → west -180, south -90, east 180, north 90; `170,10,185,20` → east 180. Clamping runs
      **before** D-20's comparison.
- [ ] **AC-3 (no crossing, D-20)** — after clamping, `west > east` → null (`170,10,-170,20`), and
      `south > north` → null (`0,20,10,10`). `west = east` and `south = north` are accepted (a line
      or a point is a valid, if thin, viewport).
- [ ] **AC-4 (canonical form)** — `toQuery()` returns `west,south,east,north` in fixed-point,
      without trailing zeros (`DbalPlaces::degrees()`'s format). So `fromQuery(toQuery(x))` equals
      `x`, and `' 11.90 ,57.6,12.1,57.8'` canonicalises to `11.9,57.6,12.1,57.8`.

### The list (real DB, DAMA): D-10, D-12, D-21, D-22

- [ ] **AC-5 (who is listed)** — anonymous `GET /places` → 200. The cards are exactly Fret Shop,
      Rock Bunker and Sound Garage, in `published_at DESC` order. Neither the draft nor the withdrawn
      place appears. Each card holds the name linked to `/places/{id}`, the kind label and the
      address, plus `data-lat`/`data-lng` in `degrees()` form. *"3 places"*.
- [ ] **AC-6 (order, D-22)** — withdrawing and republishing Rock Bunker moves it to the top
      (`published_at` moved, D-9). Two places with the same `published_at` are ordered by `id DESC`.
      The fixture sets equal instants.
- [ ] **AC-7 (viewport, D-21)** — `GET /places?bbox=` **G** lists exactly Rock Bunker and Sound
      Garage, with *"2 places in the map area"* and a **Show all places** link to `/places`.
      **Edges are inclusive**: a place exactly on each of the four edges is listed. A place 0.000001°
      outside each edge is not.
- [ ] **AC-8 (lat/lng not swapped)** — a place at (11.95, 57.7), lat and lng swapped relative to
      Gothenburg, is **not** in **G**. A box built by swapping **G**'s axes (`57.6,11.9,57.8,12.1`)
      does not list the Gothenburg places.
- [ ] **AC-9 (kind)** — `?kind=studio` lists only Sound Garage. `?kind=shop&bbox=`**G** lists none
      and shows *"No places in this area. Zoom out or show all places."* The kind `<select>` keeps
      the chosen value.
- [ ] **AC-10 (hostile input is dropped, not refused)** — each of `?kind=pub`, `?kind[]=studio`,
      `?bbox[]=1`, `?bbox=x`, `?bbox=170,10,-170,20`, `?page=0`, `?page=-1`, `?page=abc`, `?page[]=2`,
      `?page=51`, `?page=1e1` → **200**. It renders exactly what the URL without the bad parameter
      renders, comparing `<main>` byte for byte after the established normalisation. No 400 and
      no 500 (the `InputBag` footgun: the query is read once with `->all()`).
- [ ] **AC-11 (paging)** — with 45 published places: page 1 has 20 cards and an *Older* link only,
      page 2 has 20 and both links, page 3 has 5 and *Newer* only. `?page=4` renders *"No places on
      this page."* with a link to page 1, and still 200. Links keep `kind` and `bbox`.
      `MAX_PAGE = 50`.
- [ ] **AC-12 (surviving URL)** — `<main class="places-index">` carries `data-places-url`: the
      path with only the surviving parameters (`kind` if valid, `bbox` canonical if valid, `page` if
      > 1), in that order. `?bbox=%2011.90,57.6,12.1,57.8&utm=x&kind=pub` →
      `/places?bbox=11.9%2C57.6%2C12.1%2C57.8`. The kind form carries `bbox` as a hidden field
      **only** when one survives.

### Privacy and budget

- [ ] **AC-13 (one statement, read-only)** — every `GET /places` above issues **exactly 1**
      statement (`QueryRecordingStatement`; the signed-in user refresh excluded), with
      `COUNT(*) OVER ()` for the total. No `INSERT`/`UPDATE`/`DELETE`. An out-of-range page (AC-11)
      is still 1 statement.
- [ ] **AC-14 (columns)** — the statement names its columns: it never names `owner_id`, `phone`,
      `telegram`, `website`, `rooms`, `description` or `*`. It filters `status = 'published'` **in
      SQL** (a fixture with the filter removed would list the draft). It binds `:west/:south/:east/:north`
      and `:kind` as parameters. No value is interpolated, and `now()` is not used.
- [ ] **AC-15 (rate limit)** — with the `places` bucket exhausted through `limiter.places`
      (`ClearsRateLimiters`), `GET /places` → **429** with `Retry-After` and **zero** statements. The
      limiter is keyed by `getClientIp()` and separate from `browse` (exhausting one leaves the other
      untouched). In prod, `PLACES_RATE_LIMIT=60` per minute, sliding window.
- [ ] **AC-16 (layout and analytics)** — `/places` extends `base.html.twig` and keeps the `analytics`
      block (public, no token in the URL. `data-exclude-search` already drops `bbox`). The layout
      nav has a **Places** link to `/places` for anonymous and signed-in visitors.

### Map enhancement (markup, scans; then hand-checked in Chromium)

- [ ] **AC-17 (structure)** — the page renders
      `<div data-controller="places-map" data-places-map-default-value="…">`. Inside it, in order:
      a `role="status"` line, `<div class="places-map" data-places-map-target="map" hidden>` and
      `<main class="places-index">`. **The map container and the status line are outside `<main>`.**
      Each card has a `<button type="button" … hidden>Show on map</button>`. Without JS no map and
      no button are visible.
- [ ] **AC-18 (scans: `PlacesMapScanTest`)** — `assets/controllers/places_map_controller.js` begins
      with `/* stimulusFetch: 'lazy' */`. It has no `'input'` listener. It references neither
      `tile.openstreetmap.org` nor `Icon.Default` nor `marker-icon` (pins are `L.divIcon`, because
      Leaflet's default icon images do not resolve under AssetMapper). It contains
      `openstreetmap.org/copyright` and `/tiles/{z}/{x}/{y}.png`. No template or asset references
      `tile.openstreetmap.org`.
- [ ] **AC-19 (no fragment path)** — a `fetch` with the controller's headers and a plain navigation
      of the same URL return byte-identical bodies (ADR-0028's AC-1 shape). `app_places` is
      the only route that serves the list.
- [ ] **AC-20 (hand-checks, Chromium, recorded in the commit message)**: (1) the map appears with
      one pin per card and the attribution is visible; (2) a pan sends **one** request after 400 ms,
      swaps the cards and pins, and `replaceState`s a `bbox` URL (Back leaves `/places`); (3)
      selecting a card pans to its pin and sends **no** request, and tapping a pin highlights its
      card; (4) on a 375 px viewport the cards swipe with snap and the centred card's pin is
      selected, with no request; (5) a kind change `pushState`s, and Back restores the previous
      list; (6) with the bucket exhausted the status line says when to retry and the cards stay;
      (7) with `/tiles/` blocked (DevTools), the pins and list still work on a grey map, and the
      console has no uncaught error; (8) with the controller's JS blocked, the page is the JS-free
      list; (9) panning produces no extra Umami page view per move (network tab).

### Tiles and build (ADR-0038 recommended option)

- [ ] **AC-21 (tile proxy config: `TileCacheConfigTest`, reads `docker/nginx/default.conf` and
      `dev.conf`; skipped inside the dev container, read by CI, the `DefaultScheduleTest` shape)** —
      a `location` matching only `^/tiles/(1?[0-9])/[0-9]{1,6}/[0-9]{1,6}\.png$` (z 0–19), with
      `proxy_pass https://tile.openstreetmap.org`, **`proxy_pass_request_headers off`**, an explicit
      `User-Agent` naming muzbar.com and a contact (Q10), `Referer` set to `https://muzbar.com/`,
      `proxy_cache` with `proxy_cache_valid 200 7d`, `proxy_cache_use_stale error timeout updating`,
      and `proxy_ssl_server_name on`. **No** `Cookie`, `X-Forwarded-*`, `Forwarded` or `X-Real-IP`
      header is set toward the upstream. `/tiles/20/0/0.png` and `/tiles/0/0/0.jpg` match no tile
      location (they fall through to Symfony's 404).
- [ ] **AC-22 (image)** — the Dockerfile's `ls` names `public/assets/vendor/leaflet/leaflet.index-*.js`,
      `public/assets/vendor/leaflet/dist/leaflet.min-*.css` and
      `public/assets/controllers/places_map_controller-*.js`. `importmap.php` keeps
      `declare(strict_types=1)`. Leaflet is pinned at **1.9.4**.
- [ ] **AC-23 (deploy)** — `deploy.yml`'s smoke check reads the three asset URLs from `/places`'
      HTML. It fetches each: 200, a `javascript` or `text/css` content type. It fetches
      `/tiles/0/0/0.png`: 200, `image/png`. Each failure has its own `::error::` line.

### Cross-cutting

- [ ] **AC-24 (isolation)** — `DirectoryIsolationTest` stays green and covers `BoundingBox`. No
      `Domain/Directory` file imports Search's or Listing's types. The `|raw` scan over
      `templates/directory/` stays green.
- [ ] **AC-25 (silence)** — every dropped parameter logs nothing at `error`. The 429 logs only
      Symfony's own `request.ERROR` record (the `ErrorListener`, app-wide, as for `/browse`'s 429 and
      a bad-CSRF 403) and no IP. `RecordingSentryTransport` stays empty. *(Amended at T16, 2026-12-11:
      the original "the 429 logs nothing at `error`" was unkeepable without app-wide listener changes;
      the test won, on purpose.)*
- [ ] **AC-26 (tests bite)** — each mutation fails a named test, recorded in the commit message:
      - (a) `status = 'published'` removed from the list statement → AC-5 / AC-14
      - (b) `owner_id`, a handle, `rooms` or `*` selected → AC-14
      - (c) an edge made exclusive (`>`/`<`) → AC-7
      - (d) latitude and longitude swapped in the predicate → AC-8
      - (e) `BoundingBox` accepts `west > east` (or treats it as crossing) → AC-3 / AC-10
      - (f) `BoundingBox` refuses out-of-range values instead of clamping → AC-2
      - (g) clamp after the D-20 comparison → AC-2 (`170,10,185,20` still valid, `-200,…,200` too)
      - (h) `is_numeric()`/`(float)` parsing → AC-1 (`1e1`, `0x1A`)
      - (i) ordered by `id` only (republish not moved up) → AC-6
      - (j) `$request->query->get('kind')` (or `all('bbox')`) instead of one `->all()` → AC-10 (400)
      - (k) an unknown kind or bad bbox answered 404/400 → AC-10
      - (l) the limiter consumed after the statement, or not at all → AC-15
      - (m) the total read by a second statement → AC-13
      - (n) the kind not bound into the statement (filtered in PHP) → AC-9 / AC-13
      - (o) `page` > `MAX_PAGE` not dropped → AC-10
      - (p) `data-places-url` built from the raw query → AC-12
      - (q) the map container or status line moved inside `<main>` → AC-17
      - (r) the controller loses `stimulusFetch: 'lazy'`, gains an `input` listener or uses
        `Icon.Default` → AC-18
      - (s) a tile URL pointing at `tile.openstreetmap.org` in JS or Twig → AC-18
      - (t) attribution removed → AC-18 / AC-20(1)
      - (u) `proxy_pass_request_headers off` removed, or an `X-Forwarded-For` added → AC-21
      - (v) the tile location's zoom bound widened to 20+ → AC-21
      - (w) a header-dependent branch in the controller (`isXmlHttpRequest()`) → AC-19
      - (x) a programmatic `panTo`/`fitBounds` triggers a request → AC-20(3)/(4) (by hand)
- [ ] **AC-27** — `make check` green, `make test` passes **twice in a row**, Deptrac 0 violations with
      `--fail-on-uncovered`, the CI-mode run (`php -d zend.assertions=-1 vendor/bin/phpunit`) green,
      `make migration.make` empty (no migration), or, if T13 added the index, empty after it.

---

## Failure contract

| Condition | Expected behaviour | Kind |
|---|---|---|
| `bbox` malformed, array-shaped, crossing the antimeridian, or `south > north` | Dropped: the page renders unboxed, 200, and the surviving URL omits it (D-19/D-20) | hostile / stale URL |
| `bbox` values outside the planet | Clamped to ±90 / ±180, then used (D-19) | by design |
| `kind` unknown or array-shaped | Dropped: all kinds, 200 | hostile URL |
| `page` malformed, < 1, > 50 or array-shaped | Dropped: page 1, 200 | hostile URL |
| `page` within 1–50 but past the last page | 200, *"No places on this page."* + a link to page 1 | stale URL |
| No places in view | 200, *"No places in this area. Zoom out or show all places."* (the link drops `bbox`) | empty |
| No published places at all | 200, *"No places yet."* The map opens at the default centre (Q3) | empty |
| More than 20 in view | 20 cards and pins, the count line says *"N places in the map area"*, the pager pages. Zooming in narrows the list | ceiling (`ponytail:`) |
| Rate limit exceeded | **429** + `Retry-After`, before any statement. JS: the cards stay, and the status line says *"Too many requests. Try again in N seconds."* | abuse / fast panning |
| Any other non-200, a network error, or a 200 without `main.places-index` (JS) | `location.assign(url)`: the visitor gets the JS-free page (ADR-0028 d.5) | degrade |
| Leaflet or the controller fails to load | The map container stays `hidden`. The JS-free list is the page | degrade |
| Tile upstream down, slow or blocking us | nginx serves stale cached tiles (`use_stale`), else 502/504 per tile. The map is grey where uncached, while pins, cards and list keep working. No PHP involvement, no Sentry event | dependency |
| A tile path outside the pattern (`/tiles/20/…`, `.jpg`, letters) | No tile location matches. Symfony's 404 | hostile |
| Postgres down | The usual 500 | dependency |
| Redis down | The limiter throws, so 500 (as `/browse`) | dependency |

---

## Questions for the owner

Each has a recommended default, and the plan is written to the default. Answer at the approval gate.

- **Q1 — Split out the pin picker?** **Recommend: yes, as item 3b `directory-pin-picker`**,
  inserted before `listing-location`. This slice is already a new page, a new JS controller, a new
  importmap package, a new nginx location and an ADR. The picker is a second controller on a
  different page (the owner's form, a click/drag that writes two inputs, its own hand-checks), and
  `listing-location` will want it shaped for two forms. Built after this slice, it is small:
  Leaflet and the tiles already exist.
- **Q2 — Tile source (ADR-0038).** Options (detail in plan D1):
  **A.** The browser fetches `tile.openstreetmap.org` directly. Zero infra. But every visitor's IP
  and User-Agent go to OSMF (UK), which **contradicts ADR-0003 d.4's premise** ("no third party
  receives data"), and the privacy policy must name OSMF. No SLA, and OSMF may block without
  notice.
  **B.** A keyed provider's free tier (MapTiler, Stadia, Thunderforest). The same IP leak, to a
  commercial party, plus a key in page source, a quota cliff and a sign-up. *Not recommended.*
  **C.** Self-hosted PMTiles served by nginx with Range requests. No third party at all, but it
  needs `pmtiles` **and** `protomaps-leaflet` (the vector renderer is *in maintenance mode*; the
  alternative is MapLibre GL, a much bigger dependency). It also needs a region extract on disk to
  size against the box and refresh by hand, and the map is blank outside the extract.
  **D.** *(recommended)* **An nginx caching proxy for OSM raster tiles** at `/tiles/{z}/{x}/{y}.png`
  that forwards **no** client header. The visitor's browser talks only to muzbar.com, so ADR-0003
  d.4 stays true. Leaflet is the only new dependency, and it covers the whole world. OSMF's policy
  allows it with conditions (a contactable User-Agent; honour cache headers or ≥ 7 days; do not strip
  the Referer). It also says it *"generally does not recommend"* proxies. **Ceiling:** all
  visitors share the box's IP, so if OSMF ever blocks it, every map goes grey at once. Cached tiles
  keep serving stale, the list still works, and C is the documented way out.
- **Q3 — Default view when there are no places.** **Decided (owner, 2026-12-10): Stockholm**
  (59.3293, 18.0686, zoom 11). Used only when the page has no pins and no `bbox`.
  Otherwise the map fits the pins.
- **Q4 — Pins: the current page's 20, or every place in view up to a cap?** **Recommend: the
  page's 20** (one statement, cards = pins, `ponytail:` on the ceiling). A second pin set (≤ 200
  places, no cards) would mean a second result shape in the one response and a second statement.
  Trigger to revisit: a city viewport routinely holds more than 20 places.
- **Q5 — Rate limit.** **Recommend: `places`, sliding window, 60/min per IP** (`PLACES_RATE_LIMIT`),
  separate from `browse`'s 30. A request here is one cheap statement, not `/browse`'s
  planner-bound page. A visitor panning a map naturally sends more requests than one ticking facets,
  and the 400 ms debounce and abort bound it.
- **Q6 — Kind filter: one kind or several?** **Recommend: one** (`<select>`, *All kinds* default).
  Several kinds (`kind[]` checkboxes) is a small change later, and a stored-alert-like shape does
  not exist here, so nothing would need migrating.
- **Q7 — Route and nav wording.** **Recommend: `/places`** (the collection of `/places/{id}`), and
  a nav link **Places**. The roadmap says "the public map". The page is a list that becomes a map.
- **Q8 — Order: newest *published* first** (`published_at DESC, id DESC`). This means withdrawing
  and republishing moves a place to the top (D-9 moves `published_at`). **Recommend: accept.**
  Republishing is the owner's own act and costs them a withdrawal, and Billing (item 8) will own
  "first" properly.
- **Q9 — No antimeridian.** **Recommend: the map does not wrap** (`noWrap`, `maxBounds` = the
  world) and a viewport never crosses 180° (D-20). Splitting the predicate into two longitude
  ranges is four lines, but no Gothenburg-centred directory needs the Pacific. The test would be
  the only caller.
- **Q10 — The tile cache's contact.** **Decided (owner, 2026-12-10):** the owner's email address.
  It is **not committed**: the box `.env` holds `TILE_PROXY_CONTACT` (set by the owner), nginx
  reads it at start via its `templates/` envsubst, and the User-Agent is
  `muzbar.com tile cache (+https://muzbar.com/; ${TILE_PROXY_CONTACT})`. `deploy.yml` fails if it
  is empty (tiles must not ship without a contact).
  The tiles must not ship without it.

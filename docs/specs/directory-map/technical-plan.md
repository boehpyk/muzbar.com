# Technical Plan: directory-map

> The *how*. Disposable. Written after the feature-spec is drafted, approved with it before any code.
> Follows DDD canonical order. Decisions are numbered **D1…** so ADR-0038 can cite them. Rules
> continue ADR-0036's **D-** series at **D-19** (D-18 was the last, `directory-rooms-equipment`).

## Decisions

**D1 — Tile source: an nginx caching proxy for OSM raster tiles, forwarding no client header**
(Q2, ADR-0038).

| Option | Third party sees the visitor? | New deps | Infra | Coverage | Failure |
|---|---|---|---|---|---|
| A. Browser → `tile.openstreetmap.org` | **Yes**: IP, UA, origin Referer, to OSMF (UK). ADR-0003 d.4's premise broken; privacy policy must name OSMF | Leaflet | none | world | OSMF blocks a *site* by Referer; no SLA |
| B. Keyed provider free tier | **Yes**, a commercial party, plus a key in the page | Leaflet | sign-up, key in `.env` | world | quota cliff, then blank |
| C. Self-hosted PMTiles (nginx Range) | No | Leaflet + `pmtiles` + `protomaps-leaflet` (maintenance mode) or MapLibre GL | an extract on a volume, refreshed by hand, sized against the box | the extract's region only | none external |
| **D. nginx `proxy_cache` of OSM raster** *(chosen)* | **No**: OSMF sees the box's IP, our UA, and Referer `https://muzbar.com/` | Leaflet | one `location` + `proxy_cache_path` in both nginx confs | world | OSMF blocks the box. Stale cache keeps serving; the list keeps working; C is the exit |

D keeps ADR-0003's 2026-11-26 d.4 *"no third party receives data"* true **by construction**:
`proxy_pass_request_headers off` drops every client header (Cookie, `X-Forwarded-For`, which
Traefik adds, Accept-Language). Only `Host`, an explicit `User-Agent` and `Referer` are set. OSMF
policy conditions, from its §3/§5 (fetched 2026-12-10): a clear, contactable UA (no generic
`nginx`); honour cache headers or cache ≥ 7 days; do not strip or blank the Referer; no
pre-seeding or bulk fetching (we fetch only what browsers ask for). Attribution *"© OpenStreetMap
contributors"* linked to `/copyright`, visible, bottom-right (Leaflet's attribution control).
Leaflet itself is downloaded by `importmap:install` at image build and served from our domain, so
there is no CDN third party.

Config sketch (both `default.conf` and `dev.conf`; the exact text lands in T10):
`proxy_cache_path /var/cache/nginx/tiles levels=1:2 keys_zone=tiles:10m max_size=1g inactive=30d
use_temp_path=off;` in `http {}`. Then
`location ~ ^/tiles/(1?[0-9])/([0-9]{1,6})/([0-9]{1,6})\.png$ { proxy_pass
https://tile.openstreetmap.org/$1/$2/$3.png; proxy_pass_request_headers off; proxy_set_header Host
tile.openstreetmap.org; proxy_set_header User-Agent "…"; proxy_set_header Referer
"https://muzbar.com/"; proxy_ssl_server_name on; resolver 127.0.0.11 valid=60s ipv6=off;
proxy_cache tiles; proxy_cache_valid 200 7d; proxy_cache_use_stale error timeout updating http_500
http_502 http_503 http_504; proxy_cache_lock on; add_header X-Cache-Status $upstream_cache_status;
}`. Note that `proxy_pass` with variables needs the `resolver`. The cache lives in the container
(lost on recreate, which is fine for a cache). `ponytail:` no per-visitor tile rate limit: a
scraper could fetch OSM through our IP. The upgrade is Traefik's `rateLimit` middleware on
`/tiles` keyed on the client IP (nginx cannot key on it without realip, which is forbidden).

**D2 — No `MapPort`, and so no Application layer.** Constitution §4.3 lists `MapPort` among the
ports that keep vendors swappable. A port exists so the **inside can reach the outside** (the
`identity-password-changed-notification` lesson), and here nothing inside calls a map vendor: the
browser asks nginx for images. The swappable part is one URL template in the controller and one
nginx `location`. ADR-0036 already said `MapPort` *"waits for an inside caller"*. ADR-0038 records
the answer, and T0 amends Constitution §3's *Maps* row to *"Leaflet + OSM raster tiles through an
nginx cache (ADR-0038); no `MapPort` until PHP calls a map service (geocoding)"*. The list read
follows ADR-0036 d.11's shape: controller → `DbalPlaces` (a read model with no port), with no
handler. Search has a handler only because ADR-0002 put a `SearchPort` there.

**D3 — The policy that can be wrong goes in the Domain: `BoundingBox`.** It is a value object in
`Domain/Directory/ValueObject/`. It is pure, its constructor is private, and it has one door,
`fromQuery(string): ?self`. It returns **null** for "no viewport" (drop, never throw: a read's
answer to a bad URL is the unfiltered page, Search's S-5 shape, ADR-0028 d.3). Its rules:

- **D-19 (grammar and clamp):** exactly four comma-separated parts, `west,south,east,north`
  (Leaflet's `toBBoxString()` order, also OGC's). Each part, after `trim(' ')`, matches **`GeoPoint`'s
  grammar copied** (`/^-?[0-9]{1,3}(?:\.[0-9]+)?$/D`, ≤ 32 bytes, no `/u`). It is not reused:
  `GeoPoint::parse()` is private and refuses ranges, and this rule clamps. Each part's docblock names
  the twin. Values are then **clamped** to the planet (lat [-90, 90], lng [-180, 180]), rounded to
  6 dp, `+ 0.0`. *Why clamp is safe here* (spec §teaches 1): every stored `GeoPoint` lies inside the
  planet, so a clamped viewport selects exactly what the unclamped one would. The planet's bounds
  cannot narrow, unlike the `NumberRules` that S-12 forbids clamping to.
- **D-20 (no crossing):** after clamping, `west ≤ east` and `south ≤ north`, else null. The map is
  configured so it cannot ask for a crossing box (`noWrap`, `maxBounds` = the world,
  `maxBoundsViscosity: 1`). At low zoom on a wide screen Leaflet's bounds can still exceed ±180,
  and D-19's clamp absorbs that. A crossing box (`west > east`) from a hand-made URL is dropped,
  never reinterpreted (Q9).
- **No maximum area.** The read is paged (20 rows) and counted in the same statement, so a world
  viewport costs what the unboxed list costs. The limiter bounds the rate. A max-area rule would
  only refuse a zoomed-out visitor.
- `toQuery(): string` is the canonical form (fixed-point, no trailing zeros), and accessors are
  `west()/south()/east()/north()`. There is no `contains()`: the SQL is the one definition of
  D-21, and a PHP twin with no production caller would be dead code. AC-7/AC-8 pin the SQL
  directly.

**D4 — The list read: `DbalPlaces::published(?ProviderKind $kind, ?BoundingBox $view, int $page)`.**
It returns `array{total: int, places: list<PlaceCard>}` from **one** statement:

```sql
SELECT id, kind, name, address, latitude, longitude, COUNT(*) OVER () AS total
FROM directory_service_provider
WHERE status = 'published'
  [AND kind = :kind]
  [AND latitude BETWEEN :south AND :north AND longitude BETWEEN :west AND :east]
ORDER BY published_at DESC, id DESC
LIMIT 20 OFFSET :offset
```

- **D-21 (in view):** published (D-10) ∧ `south ≤ latitude ≤ north` ∧ `west ≤ longitude ≤ east`,
  edges inclusive (`BETWEEN`). This is the one fragment. Item 5's radius will be a prefilter on
  the same box plus a haversine (ADR-0036's consequence), so it starts from here.
- **D-22 (order):** `published_at DESC, id DESC`. Paging is 20 per page, `MAX_PAGE = 50`
  (OFFSET ≤ 980). A page past the last returns no rows, and the page says so (no clamp: the total is
  unknown from zero rows, and a second statement to learn it is not worth the budget).
- Named columns. It never selects `owner_id`, a handle, `rooms` or `description` (D-12, and the
  card shows none of them). It filters status in SQL. Bounds are bound as the canonical decimal
  strings. PostgreSQL casts them against the `double precision` column (no `::` casts, the
  `::int` lesson). There is no `now()`: places have no expiry (D-10).
- Coordinates go out as `degrees()` strings (the existing formatter), into `data-lat`/`data-lng`.
- `@phpstan-type PlaceCard array{id: string, kind: ProviderKind, name: string, address: string,
  latitude: string, longitude: string}`, its own type. phpstan cannot intersect shapes.

**D5 — One route, one response: `/places` is the component** (ADR-0028 d.6, applied a second time).
`GET /places`, name `app_places`, in a new `PlacesController` (public; the existing
`PlaceController` stays one-action). Flow:

1. Consume `limiter.places` per `getClientIp()`. Refused → `TooManyRequestsHttpException` (Retry-After),
   **before any statement**.
2. `$q = $request->query->all()` once. `kind`: `is_string` → `ProviderKind::tryFrom`, else null.
   `bbox`: `is_string` → `BoundingBox::fromQuery`, else null. `page`: `is_string` ∧ `ctype_digit` ∧
   1…50, else 1. The shape normalisation stays in the controller (three parameters do not need a
   `BrowseParameters`).
3. `DbalPlaces::published()`, then render `directory/places.html.twig` with the cards, total, page,
   kind, viewport and the surviving URL (`kind`, `bbox` canonical, `page` > 1, in that order).

There is no header-dependent branch, no fragment and no JSON. The controller's `fetch` and a
navigation get the same bytes (AC-19).

**D6 — Page structure: the map survives the swap by living outside `<main>`.**

```
<div class="places" data-controller="places-map" data-places-map-default-value='{"lat":…,"lng":…,"zoom":11}'>
  <p role="status" data-places-map-target="status" class="visually-hidden"></p>
  <div class="places-map" data-places-map-target="map" hidden></div>
  <main class="places-index" data-places-url="/places?…">
    <h1 id="places-heading" tabindex="-1">Places</h1>
    <form method="get" action="/places" class="places-filter"> kind <select> · [hidden bbox] · Show </form>
    <p class="places-count">…</p>
    <ol class="places-cards">
      <li class="place-card" id="place-card-<id>" data-place-id data-lat data-lng>
        <h2><a href="/places/<id>">Name</a></h2> <p>Kind</p> <p>Address</p>
        <button type="button" data-action="places-map#select" hidden>Show on map</button>
      </li>…
    </ol>
    <nav class="places-pager">Newer · Older</nav>
  </main>
</div>
```

The controller swaps `main.places-index` only. Leaflet's instance, the status line and the map
container persist. Card ids are meaning-derived (`place-card-<uuid>`), so focus and selection
survive a swap (ADR-0028's id lesson).

**D7 — The controller `places-map`** (`assets/controllers/places_map_controller.js`, lazy). It is
about 150 lines and copies `search_controller.js`'s request policy, not its code:

- `connect()`: `await import('leaflet')` plus its CSS (an importmap CSS entry), then build the map:
  `noWrap`, `maxBounds` = world, `maxBoundsViscosity: 1`, `maxZoom: 19`, a tile layer
  `/tiles/{z}/{x}/{y}.png` with attribution
  `&copy; <a href="https://www.openstreetmap.org/copyright">OpenStreetMap</a> contributors`. Then
  un-hide the map and the card buttons. Initial view: the surviving `bbox` → `fitBounds`; else the
  cards → `fitBounds(…, {maxZoom: 14})`; else `default`. If the import fails, the map stays
  hidden and nothing else changes.
- Pins are `L.marker(latlng, {icon: L.divIcon({className: 'place-pin', …}), keyboard: true, title: name})`,
  rebuilt from `li.place-card[data-lat][data-lng]` after every swap. **Never `L.Icon.Default`**: its
  image URLs are resolved from the CSS's location and 404 under AssetMapper.
- **Programmatic moves never fetch.** A `this.quiet` flag is set before `fitBounds`/`panTo` and
  cleared by the `moveend` it causes. Only a user's `moveend` schedules a fetch (400 ms trailing,
  `AbortController` supersedes). The request URL is the kind form's `action` + its `FormData`, with
  `bbox` = `map.getBounds().toBBoxString()` and no page.
- Swap: `fetch(url)`. On 200 with `main.places-index`: replace it, redraw pins, and
  `history.replaceState` (viewport) or `pushState` (kind, pager) the response's `data-places-url`.
  On 429: the status line shows `Retry-After` and the page stays. Anything else →
  `location.assign(url)` (ADR-0028 d.5). `popstate` on our entries → re-request, without moving
  the map unless the entry has a `bbox`.
- Select: the card button, a pin click, or (only when `matchMedia('(max-width: 40rem)')` and the
  strip is the scroll container) an `IntersectionObserver` on `ol.places-cards` with threshold 0.6
  → mark `aria-current="true"` on the card and the pin's element, then `quiet` + `panTo`. A pin
  click scrolls its card into view.
- **No `input` listener.** The kind `<select>` fires `change` → submit-equivalent (pushState).

**D8 — Swipeable cards are CSS, not a library.** In `_directory.scss`, under 40rem:
`ol.places-cards { display: flex; overflow-x: auto; scroll-snap-type: x mandatory; }` and
`.place-card { flex: 0 0 85%; scroll-snap-align: center; }`. The map is about 55vh above the strip.
Wider screens get a two-column grid, map beside a vertical list, with no observer. With no JS
the list is an ordinary vertical list (the map is hidden).

**D9 — Indexes: measure, don't guess (T13).** At Directory's expected scale (hundreds of places, a
few thousand at most for years) a sequential scan of `directory_service_provider` is probably the
fastest plan. T13 seeds **10 000 published places** (raw `INSERT … SELECT generate_series`, inside
DAMA, in the test DB, with points spread over Sweden) and records `EXPLAIN (ANALYZE, BUFFERS)` for
the D4 statement for (i) the unboxed list, (ii) a Gothenburg viewport with `kind`, and (iii) a world
viewport. **Threshold:** if any execution is above **20 ms** on the dev box, add one hand-written
partial btree
`idx_directory_service_provider_published_lat ON directory_service_provider (latitude) WHERE
((status)::text = 'published'::text)`, written in PostgreSQL's normalised form (the re-diff
footgun) and declared in the mapping so `migration.make` stays empty. Then re-measure. Otherwise
there is **no migration**, and the numbers go into ADR-0038's consequences. No composite
(latitude, longitude): a btree range on the first column makes the second a filter anyway. No GiST
or PostGIS (the roadmap's lean).

**D10 — Rate limit `places`** (Q5): `sliding_window`, `%env(int:PLACES_RATE_LIMIT)%`, `1 minute`,
the shared `cache.rate_limiter` pool (`ClearsRateLimiters` covers it). `src/.env` has 60;
`.env.test` has 1 000 000 (the suite is one IP). `rate_limiter.yaml`'s closing note about how many
limiters share the pool gains one. It is injected as `RateLimiterFactoryInterface $placesLimiter`
(the `browse` shape).

**D11 — Leaflet under AssetMapper** (ADR-0027 d.7 rule). `importmap:require leaflet@1.9.4` and
`importmap:require leaflet/dist/leaflet.min.css`. Then put `declare(strict_types=1)` back in
`importmap.php`. Leaflet is imported **only** by the lazy controller, so no page but `/places`
downloads it. Dockerfile `ls` gains the three compiled files. `deploy.yml` reads their URLs from
`/places` (the CSS appears there through the importmap's CSS entry; T11 confirms the exact place
and falls back to `/login`'s importmap if needed) and fetches each, plus `/tiles/0/0/0.png`.

**D12 — Nothing else moves.** There is no aggregate method, no event (ADR-0036 d.9: the map reads the
table), no change to `/places/{id}` or `/my-places`, no erasure-list change (no new data), and no
Umami change (`data-exclude-search` already drops `bbox`). AC-20(9) checks by hand that
`replaceState` with an unchanged path adds no page view.

## Domain layer (pure PHP)

- **Aggregate / entity changes:** none.
- **Value objects:** `BoundingBox` (D3, D-19/D-20), `final readonly`, `fromQuery(): ?self`,
  `west()/south()/east()/north(): float`, `toQuery(): string`. Its docblock names its twin
  (`GeoPoint`'s grammar) and the clamp-vs-refuse contrast with S-12.
- **Domain events:** none (D12).
- **Ports:** none (D2). No exception type either: `fromQuery()` returns null.

## Application layer

- None (D2). The read follows ADR-0036 d.11: controller → read model.

## Infrastructure layer

- **Persistence:** `DbalPlaces::published()` (D4) and the `PlaceCard` type. There is no mapping
  change unless T13 adds the index (then a mapping `<index>` plus a hand-checked migration).
- **HTTP / UI:** `PlacesController` (D5). `templates/directory/places.html.twig` (D6). A **Places**
  nav link in `base.html.twig`. Styles `_directory.scss` (D8). `assets/controllers/places_map_controller.js`
  (D7). `importmap.php` gains the Leaflet entries (D11).
- **Async / schedule:** none.
- **External:** OSM raster tiles via nginx (D1). There is no PHP adapter.
- **Ops:** `docker/nginx/default.conf` and `dev.conf` (D1). The Dockerfile `ls` and `deploy.yml`
  checks (D11). `rate_limiter.yaml`, `src/.env`, `.env.test` and `.env.example` gain
  `PLACES_RATE_LIMIT` (D10).
- **DI wiring:** autowired. The limiter is bound by argument name.

## Interface boundary & input contract

| Route | Method | In (query, all optional) | Out |
|---|---|---|---|
| `/places` | GET | `kind` ∈ {`studio`,`rehearsal_space`,`shop`}; `bbox` = `w,s,e,n` (D-19/D-20); `page` ∈ 1…50 | 200 HTML (list + map hooks), whatever the input; 429 + `Retry-After` |
| `/tiles/{z}/{x}/{y}.png` | GET | z 0–19, x/y ≤ 6 digits (nginx regex) | the OSM tile (cached), 502/504 upstream failure; anything else → Symfony 404 |

Every parameter that is malformed, array-shaped or out of range is **dropped**, never refused. There
are no route `requirements`. The query is read once via `->all()`.

## Data & migrations

- **No migration** by default. Conditional: one partial btree on `latitude` if T13 crosses the
  threshold (D9). **Migrate before or with the code** in that case. Without it, nothing is ordered.
- No new table, column or erasure-list entry.

## Test plan

- **Domain unit:** `BoundingBoxTest` (AC-1…AC-4, every listed input as data).
- **Feature (DAMA):** `PlacesIndexTest` (AC-5…AC-17, AC-19, AC-25). It uses `DirectoryFactory` for
  places in each status and sets `published_at` through publish/withdraw/publish with
  `MovableClock`, not raw SQL, where the order matters. It also uses `QueryRecordingStatement` for
  budget, columns, binds and "no `now()`", plus `ReadsListingPages`-style normalisation for AC-10's
  byte comparison.
- **Scans:** `PlacesMapScanTest` (AC-18) and `TileCacheConfigTest` (AC-21; skips when
  `docker/nginx` is not readable, the `DefaultScheduleTest` pattern).
- **Performance:** T13's measurement (D9), recorded, not asserted on time.
- **By hand:** AC-20 in Chromium (dev, real nginx + tile proxy), results in the commit message.

## Risks / open questions

- **One IP for every map** (D1, option D). An OSMF block greys every map at once. Signals: the
  deploy check, and visitors. There is no health probe (it would fetch a tile every few seconds).
  It is accepted: the list is the feature, the map is the enhancement. The exit is PMTiles (C).
- **Open-relay scraping** through `/tiles` (the `ponytail:` in D1). Low value to a scraper, since
  OSM is public, but it is our IP's reputation at stake.
- **`replaceState` and Umami**: Umami hooks the history API. Excluding search, an unchanged path
  should not count, but this is unverified, hence AC-20(9). If it does count, the fix is no URL
  update on pan, and the viewport then lives only in the map until the next pushState.
- **Leaflet CSS under AssetMapper**: an importmap CSS entry is loaded through a small JS shim. The
  deploy check must find the real file URL. T11 confirms where it appears.
- **20 pins per page** (Q4) can look sparse in a dense viewport. The count line says how many
  there are.
- **ADRs:** **ADR-0038** (new, T0) *"Directory map: OSM raster tiles through an nginx cache that
  forwards no client header; Leaflet under AssetMapper; `/places` is the component; no `MapPort`"*.
  It also records D1's table, D2 and D3's clamp rule, and D9's measured numbers once T13 runs.
  Amendments: **ADR-0036** (D-19…D-22, `/places` as the second public reader with the same column
  rules), **ADR-0028** (second page under d.6; the map outside `<main>`; `replaceState` for viewport
  moves vs `pushState` for filters), **ADR-0027** (Leaflet as a package; three `ls` lines and
  three fetches), **ADR-0003** (d.4 re-read: tiles are a third-party request avoided by the proxy;
  choosing option A would reopen the privacy-policy item), **ADR-0026** (a second public limiter,
  `places`, 60/min). **Constitution §3** *Maps* row (D2).
- **Proposed roadmap edit** (Q1): insert **3b `directory-pin-picker`** before item 4.

---
paths:
  - "src/src/*/Directory/**"
  - "src/src/Infrastructure/Listing/Form/**"
  - "src/templates/directory/**"
  - "src/templates/listing/**"
  - "src/assets/controllers/**"
  - "docker/nginx/**"
  - "docker-compose*.yml"
  - ".github/workflows/**"
  - "src/tests/**/Directory/**"
---

# The places map, tile cache and pin picker

**The directory map** ([ADR-0038](../../docs/adr/0038-directory-map-osm-raster-tiles-through-an-nginx-cache-places-is-the-component.md);
runbook docs/infrastructure.md §*Directory: map tiles*):

- **`/places` is one route, one statement, one limiter token.** Never a fragment/JSON endpoint, a
  header branch (`isXmlHttpRequest()`) or a second statement for the total or for "more pins" —
  `PlacesIndexTest` counts statements. More than 20 in view is a `ponytail:` (zoom in or page).
- **`photos` comes from a subselect, never the outer select list**: `COUNT(*) OVER ()` keeps every matching row with its
  columns, and with photos in them it spills to disk, past the 20 ms budget (measured, ADR-0038).
- **The cover in a card's `h2` must add no text** (`alt=""`): the script titles the pin with the `h2`'s text.
- **Drop, never refuse.** `kind`, `bbox`, `page` are read once from `$request->query->all()`; a bad
  one renders the page without it (200). Never `InputBag`'s typed getters (a 400 on `kind[]=x`).
- **`BoundingBox` clamps; `GeoPoint` refuses — never "align" them.** Clamp **before** D-20's
  `west ≤ east`; no antimeridian crossing (a crossing box is dropped). No `contains()` in PHP — the
  SQL `BETWEEN` is D-21's one definition (edges inclusive; mutation (c)).
- **The map container and status line live outside `<main>`** — inside, every swap destroys Leaflet.
- **Programmatic map moves never fetch** (the `quiet` flag): a `panTo` from a card swipe that
  re-requested would change the list under the visitor's thumb. Only a user `moveend` fetches.
- **Pins are `L.divIcon`, never `L.Icon.Default`** — its image URLs resolve against the CSS's
  location and 404 under AssetMapper. `PlacesMapScanTest` scans for it.
- **No `tile.openstreetmap.org` in JS or Twig** — the browser talks only to muzbar.com; tiles come
  from `/tiles/{z}/{x}/{y}.png`.
- **The tile proxy forwards no client header** (`proxy_pass_request_headers off`). nginx's default
  forwards every request header, so OSM would get the **session cookie** and Traefik's
  `X-Forwarded-For` (every visitor's IP). Only `Host`, `User-Agent` and `Referer` are set.
  `TileCacheConfigTest` reads both confs (skipped inside the dev container; CI reads them — to run
  it locally, mount `docker/` at `/var/www/docker` in a `run --rm` of `app`).
- **The tile cache key is `"tiles/$1/$2/$3"`, never the default** — the default includes the query
  string, so `/tiles/0/0/0.png?r=<random>` is a MISS that reaches OSM every time and the cache stops
  protecting the box's IP. OSM answers x/y beyond 2^z with a **400**, cached 1 h with 404s. The
  location is `limit_except GET` (a POST would be forwarded with its body) and verifies the upstream
  certificate (`proxy_ssl_verify on`, the image's CA bundle). `TileCacheConfigTest` pins all three.
- **The map reads the bbox from `main[data-places-url]`, never the address bar** — the server may
  have dropped or clamped it, and a programmatic move never refetches to correct the mismatch. It
  sends bounds with `toFixed(6)`, never `toBBoxString()`: JS prints `|x| < 1e-6` as `5e-7`, which
  `BoundingBox` refuses, silently unfiltering the list.
- **The nginx confs are envsubst templates now** (mounted at `/etc/nginx/templates/default.conf.template`):
  `${TILE_PROXY_CONTACT}` is filled at container start, from the box `.env` (deploy refuses it empty).
  A new `${VAR}` in the conf must be in nginx's `environment:` in **every** compose file (prod, dev,
  bench), or nginx serves the literal. The tile regex is **double-quoted** — `{1,6}` unquoted opens a
  block and nginx fails to start. After editing a bind-mounted conf, `up -d --force-recreate nginx`.
- **OSMF can block the box's IP**, and then every map goes grey at once; stale cache keeps serving,
  the list still works, PMTiles is the exit (ADR-0038). `/tiles` has no per-visitor rate limit
  (`ponytail:` — Traefik `rateLimit` on `/tiles`). The cache lives in the container: lost on recreate.
- **The `places` limiter shares the `cache.rate_limiter` pool** (`ClearsRateLimiters`); 1 000 000 in
  the test env. A test wanting the 429 exhausts `limiter.places`.
- **Leaflet's JS, CSS and `places_map_controller` each have a Dockerfile `ls` and a `deploy.yml`
  fetch** (from `/places`' importmap — the CSS is a `data:` shim there, not a `<link>`; `/login`'s
  importmap lacks them), plus `/tiles/0/0/0.png`. Re-add `declare(strict_types=1)` after
  `importmap:require`.

**The pin picker** (directory-pin-picker; ADR-0038 amendment):

- **The map writes into the form, never past it.** No `fetch`, `submit()`/`requestSubmit()`,
  geolocation or storage in `pin_picker_controller.js` (`PinPickerScanTest`). A picker that saves on
  its own is a second write path and a second parser.
- **Every input write is `toFixed(6)` of `latlng.wrap()`** — `String(0.0000005)` is `5e-7`, which
  `GeoPoint` refuses, so an owner near the equator would get a refusal for a number they never typed.
  `valueAsNumber` and `setAttribute('value', …)` print with the same JS rule, so the scan refuses
  them too — "every `.value =`" is not "every write" (found by `/verify`).
- **The map has `keyboard: false`** (like the pin): Leaflet's keys only pan and none places a pin, so
  a focusable map is a dead tab stop. The two inputs, before it in the DOM, are the keyboard path.
- **The JS "valid pair" is `GeoPoint::parse()`'s grammar verbatim — change both in one PR.** The scan
  extracts the pattern and `MAX_INPUT_LENGTH` from `GeoPoint.php`. Never `Number.isFinite(Number(v))`
  (accepts `1e1`/`0x1A`, so the pin would show a point Save refuses). It only decides whether a pin is
  drawn.
- **Targets go in the form type's `attr`**, so they travel with the field. The plan's reason —
  "a `form_row(…, {attr: …})` override replaces `step`/`min`/`max`" — was **wrong**: `FormRenderer`
  merges `attr` with `array_replace` (mutation (m) was equivalent). Verify a framework claim before
  building a guard on it.
- **`sync` is on `change` only** — no `input`/key listener (a pin jumping per keystroke).
- **Its compiled file has its own Dockerfile `ls` and a `deploy.yml` fetch from `/places`' importmap**
  (the form is behind login; every app controller is in every page's importmap).
- **Resolved by `listing-location`:** inside a Live Component a value written without an event is
  reverted by the next morph, so `setPin` now dispatches a bubbling `change` on both inputs (under a
  `writing` flag `sync` returns on) and the listing form's map wrapper is `data-live-ignore`
  (ADR-0039 D8). The place form behaves as before.

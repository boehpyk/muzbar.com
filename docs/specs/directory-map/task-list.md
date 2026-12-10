# Task List: directory-map

> Ordered, small tasks in DDD canonical order. Each should be reviewable in < 5 minutes and is one
> commit on `feature/directory-map`. Run `make check` before each commit. Check off as you go.

**Status:** Approved by owner 2026-12-10 (Q3 Stockholm, Q10 contact via env; rest as recommended). Written to the recommended defaults: pin
picker split out to 3b; tiles via the nginx cache (option D).

**Rules for the whole slice:**
- `/places` is the component: one route, one response, one statement, one limiter token. No
  fragment, JSON or header-dependent branch (ADR-0028 d.6).
- Every bad parameter is **dropped**, never refused. Read the query once with `->all()`. Never use
  `InputBag`'s typed getters.
- The list statement names its columns. It filters `status = 'published'` in SQL and never
  selects `owner_id`, a handle, `rooms` or `description`. Bounds are bound, never interpolated.
- The map container and status line live **outside** `<main>`. Programmatic map moves never fetch.
- No tile URL to `tile.openstreetmap.org` in JS or Twig. The tile proxy forwards **no** client header.
- After every `importmap:require`, put `declare(strict_types=1)` back in `importmap.php`.

## Decisions & prerequisites
- [x] **T0:** `/adr` → **ADR-0038** (plan D1 table + D2 + D3's clamp rule + D5–D7; alternatives A/B/C;
      consequences incl. the one-IP ceiling and the scraping `ponytail:`), plus dated amendments:
      ADR-0036 (D-19…D-22, the second public reader), ADR-0028 (second page under d.6; map outside
      `<main>`; replace vs push), ADR-0027 (Leaflet; `ls` + fetch lines), ADR-0003 (d.4 re-read),
      ADR-0026 (the `places` limiter), and Constitution §3 *Maps* row (no `MapPort`). Roadmap:
      insert item **3b `directory-pin-picker`**. No code.

## Domain (`Directory`)
- [x] **T1:** `BoundingBox` VO: `fromQuery(): ?self` (grammar copied from `GeoPoint`, docblock
      naming the twin; clamp, then round, then D-20), accessors, `toQuery()`.

## Infrastructure
- [x] **T2:** `DbalPlaces::published(?ProviderKind, ?BoundingBox, int $page)`. The one statement
      (D4: `COUNT(*) OVER ()`, named columns, `BETWEEN` on bound strings,
      `ORDER BY published_at DESC, id DESC`, `LIMIT 20 OFFSET`), the `PlaceCard` type, and
      `PER_PAGE`/`MAX_PAGE` constants.
- [ ] **T3:** The `places` limiter in `rate_limiter.yaml` (+ the pool-count note), with
      `PLACES_RATE_LIMIT` in `src/.env` (60), `.env.test` (1 000 000) and `.env.example`.
- [ ] **T4:** `PlacesController` (`GET /places`, `app_places`): limiter first, then the shape
      normalisation (D5.2), the read, and the surviving URL.
- [ ] **T5:** `templates/directory/places.html.twig` (D6 structure: status and map outside `<main>`,
      kind form with the conditional hidden `bbox`, count and empty-state lines, cards with
      `data-lat`/`data-lng` and the hidden *Show on map* button, pager keeping `kind`/`bbox`), plus
      the **Places** nav link in `base.html.twig`.
- [ ] **T6:** `_directory.scss`: the places layout, the card strip with scroll-snap under 40rem,
      `.place-pin` (the `divIcon`), and the `[aria-current="true"]` card/pin styles.
- [ ] **T7:** `importmap:require leaflet@1.9.4` + `leaflet/dist/leaflet.min.css`. Restore
      `strict_types`.
- [ ] **T8:** `assets/controllers/places_map_controller.js` (lazy; D7). Map, tiles and attribution
      first. Pins from cards and the initial view.
- [ ] **T9:** Same controller: user-`moveend` → debounced fetch, swap, `replaceState`. Kind and
      pager → `pushState`. 429 status line, the other-failure navigate, `popstate`, the `quiet`
      flag on programmatic moves, card/pin selection and the narrow-screen observer.
- [ ] **T10:** nginx tile cache in `docker/nginx/default.conf` and `dev.conf` (D1: `proxy_cache_path`,
      the anchored z 0–19 location, `proxy_pass_request_headers off`, UA with `${TILE_PROXY_CONTACT}` from the box `.env` via nginx `templates/` envsubst, `deploy.yml` refuses it empty (Q10),
      Referer, cache validity and stale rules, resolver, `X-Cache-Status`).
- [ ] **T11:** Dockerfile `ls` for `vendor/leaflet/leaflet.index-*.js`,
      `vendor/leaflet/dist/leaflet.min-*.css` and `controllers/places_map_controller-*.js`. In
      `deploy.yml`, fetch the three from `/places`' HTML (confirm where the CSS URL appears) and
      `/tiles/0/0/0.png` (200, `image/png`), each with its own `::error::`.

## Tests (qa)
- [ ] **T12:** `BoundingBoxTest` (AC-1…AC-4, every listed input as data).
- [ ] **T13:** Measurement (plan D9): 10 000 seeded published places, then `EXPLAIN (ANALYZE, BUFFERS)`
      of the three cases, numbers recorded in the commit message and ADR-0038. Add the partial
      `latitude` index (mapping + migration, normalised `WHERE`) **only** if a case is > 20 ms.
      After that `migration.make` is empty.
- [ ] **T14:** `PlacesIndexTest` (AC-5…AC-17, AC-19, AC-25): who is listed, order + republish, edges
      ± 0.000001°, swapped axes, kind, hostile-input byte equality, paging at 45, surviving URL,
      exactly 1 statement, column/bind/`now()` scans, 429 with zero statements, `browse`
      independence, nav link, structure outside `<main>`.
- [ ] **T15:** `PlacesMapScanTest` (AC-18) + `TileCacheConfigTest` (AC-21); `DirectoryIsolationTest`
      and the `|raw` scan still green (AC-24).
- [ ] **T16:** Mutations (a)–(w) from AC-26, each run and recorded in the commit message. (x) and
      AC-20's nine hand-checks run in Chromium against dev with the real nginx proxy.

## Docs
- [ ] **T17:** `CLAUDE.md`: a status entry and a Directory-map footgun block: one route, one
      statement; drop never refuse; the map outside `<main>`; programmatic moves never fetch;
      `divIcon`, never `Icon.Default`; no `tile.openstreetmap.org` in the page; the proxy forwards no
      client header (and why the default would leak the session cookie and `X-Forwarded-For`); OSMF
      can block the box's IP; the `places` limiter is in the shared pool; Leaflet's three `ls` and
      fetch lines. `docs/roadmap.md`: item 3 ticked, 3b inserted. `docs/infrastructure.md`:
      §*Directory: map tiles* runbook (cache location, `X-Cache-Status`, what a block looks like,
      the PMTiles exit). `FORboehpyk.md` chapter: a read clamp vs a write refusal; a port with no
      inside caller; privacy as one proxy line; cards that are the list.

## Verify
- [ ] **T18:** `/verify` → reviewer PASS, AC-1…AC-27 checked, `make test` twice, CI-mode run green.

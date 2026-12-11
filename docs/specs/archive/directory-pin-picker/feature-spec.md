# Feature Spec: directory-pin-picker

> The *what & why*. Disposable: it dies once the feature ships and its behaviour lives in tests +
> code. Make it **executable** (measurable, enumerated), not pretty. Must not contradict the
> [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `directory-pin-picker`, Phase 3 item **3b**. It was split out of `directory-map` at
  that slice's plan (2026-12-10, its Q1). It builds on `directory-provider-profile` (item 1: the
  place form, `GeoPoint`) and `directory-map` (item 3: Leaflet in the importmap, the `/tiles` cache).
  It lands before `listing-location` (4), which will put the same picker on `/sell` and the listing
  edit page.
- **Bounded context(s):** **`Directory` only, and only its presentation.** That means one new
  Stimulus controller (`pin-picker`), two attributes on the place form's coordinate inputs, one
  wrapper and one map container in `directory/form.html.twig`, one SCSS rule, one Dockerfile `ls`
  line and one `deploy.yml` fetch.
  **No Domain code, no Application code, no aggregate change, no value object, no event, no port, no
  migration, no route, no controller change, no new importmap package.** Listing, Catalog, Search,
  Identity and Notification are not touched.
- **Related PRD items:** US-3 (*"so that local musicians can find my physical location via map
  searches"*: a business owner can only be found if their pin is in the right place), FR-4
  (geospatial coordinates).
- **Governing ADRs:** [ADR-0036](../../adr/0036-directory-context-service-provider-copied-lifecycle-geopoint-two-doubles-tick-guarded-by-version.md)
  (D-6, `GeoPoint`: decimal-only, 6 dp, never nullable. The coordinates are `TextType` and the VO
  is the only parser. **Unchanged.**)
  [ADR-0038](../../adr/0038-directory-map-osm-raster-tiles-through-an-nginx-cache-places-is-the-component.md)
  (tiles only from `/tiles`, `L.divIcon` never `L.Icon.Default`, fixed-point coordinates. **Amended**:
  a second Leaflet consumer.)
  [ADR-0027](../../adr/0027-symfony-ux-under-assetmapper-live-component-renders-controller-writes.md)
  d.7 + amendments (every app controller gets a Dockerfile `ls` and a `deploy.yml` fetch. **Amended**:
  applied a fourth time.)
- **Status:** Approved by owner 2026-12-11 (Q1–Q3 as recommended)
- **Date:** 2026-12-11

> **What this slice teaches, beyond the feature.**
>
> 1. **An enhancement that writes into the form, never past it.** The picker does not post, fetch,
>    or call a handler. It types two numbers into two inputs, exactly as a person would. The form
>    POST stays the only write path and `GeoPoint::fromInput()` stays the only parser. That is why
>    a slice that adds a map can have **zero** Domain and Application code and still be honest DDD.
>    The rule "the Live Component renders; the controller writes" (ADR-0027 d.1) has a JS-only twin
>    here: *the map suggests; the form decides*.
> 2. **JS reads with the server's grammar, but does not decide.** The controller's decision to show
>    a pin for typed numbers uses `GeoPoint`'s own pattern and ranges, copied and pinned by a scan.
>    If they drifted, the pin would lie about what Save will accept. The server still refuses with
>    its own message. The JS copy is a **display**, not a second parser.
> 3. **Number formatting is a contract.** `String(0.0000005)` is `"5e-7"`, and `GeoPoint` refuses
>    exponents. `toFixed(6)` never prints one in range and already matches the VO's precision.
>    `directory-map` learned this on the bbox. Here it lands in the one place a seller would see the
>    refusal.

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Pin picker** | The map on the place form (`/my-places/new`, `/my-places/{id}/edit`). A click or a drag sets one pin and writes its latitude and longitude into the two coordinate inputs. | the **places map** on `/places` (read-only, many pins) |
| **Pin** (picker) | The one draggable marker that shows the point the two inputs currently describe. No pin means the inputs do not describe a valid point yet. | a place's pin on `/places` |
| **Coordinate inputs** | The form's existing Latitude and Longitude fields. They are **the** write path and the accessible path, with or without JS. | `GeoPoint` (the VO they are parsed into on the server) |
| **Valid pair** | Both inputs match `GeoPoint`'s decimal grammar (`^-?[0-9]{1,3}(\.[0-9]+)?$`, after trimming ASCII spaces, ≤ 32 bytes) and its ranges (latitude [-90, 90], longitude [-180, 180]). | "what the server accepts": the same rule, but only the server **decides** |
| **Default view** | Stockholm, 59.3293, 18.0686, zoom 11. This is the `/places` default (directory-map Q3), used when the inputs are not a valid pair. | |

## User story

As a **place owner** adding or editing my studio, rehearsal space or shop, I want **to click the
spot on a map, or drag the pin there, and have the latitude and longitude filled in for me**, so that
**I do not have to go to openstreetmap.org and copy two numbers by hand**.

As an **owner without JavaScript, or using a keyboard or screen reader**, I want **the two number
fields to work exactly as before**, so that **the map is a convenience and never a requirement**.

## In scope

- A **`pin-picker`** Stimulus controller (lazy). It is generic: it knows only two input targets
  (`latitude`, `longitude`), a `map` target, and a `default` value `{lat, lng, zoom}`. Nothing in it
  names Directory, a place or a route, so `listing-location` can mount it on its own form by adding
  the same attributes.
- On **`/my-places/new`** and **`/my-places/{id}/edit`** (one template, `directory/form.html.twig`):
  the Location fieldset becomes the controller's element. A map container, `hidden` in the HTML,
  sits **after** the two inputs with a one-line hint. The controller un-hides it once Leaflet has
  loaded.
- **Map → inputs:** a click on the map puts the pin there. Dragging the pin moves it. Either way
  both inputs get `toFixed(6)` of the point, with the longitude wrapped into [-180, 180].
- **Inputs → map:** when an input fires `change` (blur, Enter, spinner), a valid pair moves the pin
  there and pans to it. Anything else removes the pin.
- **Initial view:** a valid pair centres the map on it at zoom 15 (Q1) with the pin. Otherwise the
  map shows the default view (Q2) without a pin.
- Tiles, attribution, `noWrap` and `maxBounds` are the same as `/places` (ADR-0038). The pin is an
  `L.divIcon` with the existing `.place-pin` style.
- **Build guards:** a Dockerfile `ls` line for `controllers/pin_picker_controller-*.js` and a
  `deploy.yml` fetch of it (ADR-0027 d.7).

## Non-goals (explicit, hold the line)

- **No geocoding and no address search box.** Typing "Kungsgatan 12" never moves the pin. The
  Address field and the coordinates stay independent (the roadmap's "no runtime geocoding" lean).
- **No reverse geocoding.** A click never fills the Address field.
- **No "use my location"** (`navigator.geolocation`). That is a permission prompt and a privacy
  question, and it belongs to `search-near` (item 5) if anywhere.
- **No Listing code.** `listing-location` (item 4) mounts the controller on its forms and owns its
  own privacy question (a coarse point). Nothing in this slice anticipates that beyond keeping the
  controller generic.
- **No server change.** No new route, no JSON endpoint, no Live Component, no change to
  `MyPlacesController`, the handlers, `GeoPoint` or `DbalPlaces`.
- **No map on the public place page** (`/places/{id}`). Its "Open in OpenStreetMap" link stays.
- **No gesture-handling plugin, no fullscreen control, no layer switcher, no search control.** These
  are Leaflet defaults only (`ponytail:` on touch scrolling, plan D8).
- **No new importmap package.** Leaflet 1.9.4 and its CSS are already there.
- **No ADR.** There are amendments only (plan D10).

## Acceptance criteria (the Definition of Done checklist)

Fixture (unless stated): a verified user **Ann** who owns one published place **Sound Garage**
stored at 57.7089, 11.9746.

### Rendering (functional, `PinPickerFormTest`)

- [x] **AC-1 (new form wiring)** — `GET /my-places/new` (Ann signed in) is 200. The Location
      `fieldset` carries `data-controller="pin-picker"` and
      `data-pin-picker-default-value` decoding to exactly `{"lat":59.3293,"lng":18.0686,"zoom":11}`.
      It contains, in document order: the latitude input with `data-pin-picker-target="latitude"`,
      the longitude input with `data-pin-picker-target="longitude"`, and **one** element with
      `data-pin-picker-target="map"` that has the `hidden` attribute. Both inputs are empty.
- [x] **AC-2 (inputs unchanged otherwise)** — on both pages each coordinate input still has
      `type="number"`, `step="any"`, `inputmode="decimal"` and its `min`/`max` (±90 and ±180), and
      the same `name` and `id` as before this slice. *(Amended at implement: the parenthesis "a
      `form_row(…, {attr: …})` override would replace the type's `attr`" was wrong — `FormRenderer`
      merges `attr` with `array_replace`. The assertion stays; mutation (m) is equivalent.)*
- [x] **AC-3 (edit form wiring)** — `GET /my-places/{id}/edit` for Sound Garage carries the same
      wiring as AC-1, with the inputs' `value` = `57.7089` and `11.9746`.
- [x] **AC-4 (a refused POST still renders the picker)** — `POST /my-places/new` with latitude
      `57,7` → 422 with `GeoPoint`'s latitude message (unchanged) and the AC-1 wiring present. The
      latitude input's `value` is `57,7` exactly as submitted. Nothing is written (`directory_service_provider`
      row count unchanged).
- [x] **AC-5 (JS-free save, unchanged)** — a POST with latitude `57.708900` and longitude `11.974600`
      (the controller's `toFixed(6)` form) saves, and the stored point reads back as `57.7089` /
      `11.9746`. The existing `MyPlacesTest` suite passes with **no test edited**.
- [x] **AC-6 (nowhere else)** — `/places` has no `pin-picker` controller and the place form has no
      `places-map` controller.

### Controller source (unit scan, `PinPickerScanTest`; comments stripped, each scan asserts it read > 1000 bytes)

- [x] **AC-7 (lazy)** — the file begins with `/* stimulusFetch: 'lazy' */`.
- [x] **AC-8 (tiles and icon)** — it names `/tiles/{z}/{x}/{y}.png` and
      `openstreetmap.org/copyright`, and never `tile.openstreetmap.org`. It contains `L.divIcon` and
      never `Icon.Default` or `marker-icon`. (The existing `PlacesMapScanTest` template/asset scan
      covers the new file automatically. AC-8 is the controller's own copy.)
- [x] **AC-9 (fixed-point, wrapped)** — every write to an input's `value` is a `toFixed(6)` result
      (`.value = ` occurs only with `toFixed(6)` on its right-hand side), and the written point comes
      from `.wrap()`. No `toString()`/`String(`/template-literal interpolation of a coordinate.
- [x] **AC-10 (no request, no submit)** — zero `fetch(`, `XMLHttpRequest`, `sendBeacon`,
      `.submit(`, `requestSubmit`, `localStorage`, `sessionStorage`, `navigator.geolocation`,
      `umami`.
- [x] **AC-11 (no keystroke listener)** — no `'input'`/`"input"` event name, no `input->` action, no
      `key(up|down|press)`. Inputs are read on `change` only.
- [x] **AC-12 (one grammar)** — the controller contains `GeoPoint`'s pattern **literally**
      (`^-?[0-9]{1,3}(\.[0-9]+)?$` in JS form) and the bounds `90` and `180`. The scan reads the
      pattern from `GeoPoint.php` and asserts the same character class and quantifiers appear in the
      controller, so a change to one without the other fails.

### Build guards (`PinPickerScanTest` reads the two files; skipped inside the dev container like `TileCacheConfigTest`, CI reads them)

- [x] **AC-13** — `docker/php/Dockerfile`'s asset `ls` names
      `public/assets/controllers/pin_picker_controller-*.js`. `.github/workflows/deploy.yml` greps a
      `/assets/controllers/pin_picker_controller-[A-Za-z0-9_-]*\.js` URL from a public page's
      importmap (plan D9) and fails with its own `::error::` unless it is served as javascript.

### In the browser (hand-checks in Chromium against dev with the real nginx proxy, recorded in the commit message)

- [x] **AC-14** — (1) New form: the map appears below the inputs at the default view with no pin. No
      console error. (2) A click puts a pin there and both inputs show six decimals
      (e.g. `57.708912`), never an exponent. Save stores that point. (3) Dragging the pin updates
      both inputs on release. (4) Typing a valid pair and pressing Tab moves the pin and pans to it.
      The zoom is kept. (5) Clearing one input, or typing `57,7`/`1e1`, then Tab removes the pin. No
      error. (6) The edit page opens on the stored point at zoom 15 with the pin. (7) A 422 re-render
      with `57,7` shows the default view, no pin, no error. (8) Clicking the map, the zoom buttons,
      the attribution area, and pressing Enter/arrow keys/`+`/`-` with the map focused never submit
      the form. (9) With the Leaflet module blocked (DevTools request blocking), the map stays hidden
      and the form saves. (10) At 375 px wide the map fits the column and the page still scrolls
      past it. (11) The Network panel shows tiles only from `/tiles/…` and no request to any
      `openstreetmap.org` host. (12) Zoomed in at 0°, 0°, a click a few metres off the equator
      writes e.g. `0.000004`/`-0.000003`, and Save accepts it. (13) The map cannot be panned past
      the antimeridian, and every written longitude is within [-180, 180].

## Failure contract

| Condition | Expected behaviour | Kind |
|---|---|---|
| JS off, or the controller or Leaflet fails to load | The map container stays `hidden`. The form is exactly the pre-slice form | degrade |
| Inputs empty on load (new form) | Default view, no pin | normal |
| Inputs not a valid pair on load (a 422 with `57,7`, `1e1`, one empty, latitude 91) | Default view, no pin, no exception. The inputs keep the submitted text (the server's message explains) | hostile / mistake |
| Input changed to a non-valid pair | The pin is removed. The map does not move. Save gets the server's usual 422 | mistake |
| Click or drag | Both inputs are overwritten with `toFixed(6)` of the wrapped point. Whatever was typed before is replaced | by design |
| Leaflet reports a longitude outside [-180, 180] | `.wrap()` brings it back. The map is `noWrap` with world `maxBounds`, so this is defence only | edge |
| Latitude near the poles | Web Mercator stops at ±85.0511°, so a click can never produce \|lat\| > 90 | edge |
| A value the JS thinks valid but the server refuses (they drift) | The server wins with its message. AC-12's scan is what stops the drift | defence |
| Tile upstream down or blocking us | Grey tiles where uncached (ADR-0038). Clicking still places the pin and fills the inputs (the map is still a coordinate grid) | dependency |
| The form is submitted while a drag is in progress | The inputs hold the last written values (written on `dragend` and on click only) | edge |

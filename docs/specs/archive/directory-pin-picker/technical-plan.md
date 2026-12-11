# Technical Plan: directory-pin-picker

> The *how*. Disposable. Written after the feature-spec is drafted, approved with it before any code.
> Follows DDD canonical order.

## Decisions

**D1 — Zero Domain and Application code, on purpose.** The aggregate (`ServiceProvider`), its
invariants (D-6: a place always has a valid `GeoPoint`), the value object (`GeoPoint::fromInput()`:
decimal grammar, inclusive ranges, 6 dp, never `-0`, never nullable), the handlers
(`RegisterServiceProvider`, `ReviseServiceProvider`) and the controller (`MyPlacesController`) are
**all unchanged**. The picker's only output is two strings typed into two inputs, so it reaches the
model exactly as a person's typing does: form POST → `TextType` → `GeoPoint::fromInput()`. Any
server change would add a second path to a rule that already has one.
- No event: nothing reacts to "a pin was moved". Saving already is the event-less write ADR-0036 d.9 chose.
- No port: nothing inside calls a map (ADR-0038 d.2, answered a second time).
- No migration, no route, no limiter: the picker makes no request except tiles, which nginx serves.

**D2 — One generic controller, `pin-picker`** (`assets/controllers/pin_picker_controller.js`,
`/* stimulusFetch: 'lazy' */`). Its contract, the only thing a form must provide:

```html
<fieldset data-controller="pin-picker"
          data-pin-picker-default-value='{"lat":59.3293,"lng":18.0686,"zoom":11}'>
  <input … data-pin-picker-target="latitude">
  <input … data-pin-picker-target="longitude">
  <div data-pin-picker-target="map" hidden></div>
</fieldset>
```

Nothing in the controller names Directory, a place, a route or a form field name. `listing-location`
mounts it by adding these attributes to its own form. Nothing is built for that now.

**D3 — Map → inputs.** `click` on the map → `setPin(e.latlng)`. `dragend` on the pin →
`setPin(pin.getLatLng())`. `setPin` takes `latlng.wrap()`, moves (or creates) the pin, and writes
`lat.toFixed(6)` / `lng.toFixed(6)` into the two inputs. It never pans or zooms: the point is
already where the user's pointer is. It does **not** dispatch `change` (that would bounce back into
D4). `listing-location` decides whether its Live Component needs one (Risk 2).
- **`toFixed(6)`, never `String()`**: JS prints |x| < 1e-6 as `5e-7`, which `GeoPoint` refuses.
  `toFixed` never uses an exponent below 1e21 and gives the VO's precision. A negative near zero
  becomes `-0.000000`, which the VO accepts and normalises to `0`. Trailing zeros (`57.708900`) are
  accepted too, and the edit page re-renders the server's trimmed form after save.
- **`wrap()`**: Leaflet's `LatLng.wrap()` brings the longitude into [-180, 180] (180 included). With
  `noWrap` and world `maxBounds` it should never be needed, but it is one call that makes AC-9's
  "always in range" true by construction. Latitude needs nothing: Web Mercator ends at ±85.0511°.

**D4 — Inputs → map, on `change` only.** `change->pin-picker#sync` on both inputs (Stimulus
actions in the target attributes' sibling `data-action`, set in the form type with the target).
`sync` reads both `.value`s. A **valid pair** (D5) moves the pin there and `panTo`s it, keeping the
zoom. Anything else removes the pin and leaves the map where it is. There is no `input` listener: a
pin jumping to `5`, then `57`, then `57.7` while someone types is noise, and `change` fires on blur,
Enter and the spinner.
- **`.value` is what the form submits**, so the JS and the server read the same string. On a
  `type="number"` input the browser already empties `.value` for text that is not a valid number
  (`57,7`). `1e1` stays, which is why D5 needs the grammar and cannot just use `Number()`.

**D5 — "Valid pair" is `GeoPoint`'s grammar, copied for display.** The pattern is
`/^-?[0-9]{1,3}(\.[0-9]+)?$/` on `value.replace(/^ +| +$/g, '')`, length ≤ 32, then
`-90 ≤ lat ≤ 90` and `-180 ≤ lng ≤ 180`. This is the same order and the same rule. It decides only
whether a pin is drawn. A docblock names its twin (`GeoPoint::parse()`) and AC-12's scan pins them
together. The alternative, `Number.isFinite(Number(v))`, is the same size and wrong on `1e1`/`0x1A`:
it shows a pin for numbers Save will refuse.

**D6 — Initial view.** On `connect`: load Leaflet (`import('leaflet')` + its CSS, as `places-map`
does). If it fails, `return`, and the map stays `hidden`. Otherwise un-hide, build the map with the
`/places` options (`maxBounds` world, `maxBoundsViscosity: 1`, `maxZoom: 19`, tile layer `noWrap`,
`bounds` world, attribution), then:
- a **valid pair** → `setView(point, 15)` (Q1) plus the pin;
- otherwise → `setView(default, default.zoom)` (Q2), no pin. A 422's garbage takes this branch. It
  never throws.

`disconnect()` → `map.remove()`.

**D7 — Copied from `places-map`, not shared.** `TILES` and `ATTRIBUTION` (two constants), the map
options and the `divIcon` (`className: 'place-pin'`, `iconSize: [18, 18]`, existing SCSS) are copied.
A shared `assets/map.js` module would be a third compiled file. A static import from both lazy
controllers needs its own Dockerfile `ls` and `deploy.yml` fetch (ADR-0027 d.7) to guard about ten
lines. The scans check both copies (`PlacesMapScanTest` already scans all of `assets/` for the tile
host). `ponytail:` in the controller: extract a module when a third map controller appears.

**D8 — Accessibility and the form.**
- The **inputs are the accessible path** and come first in the DOM. The map follows them with a
  visible hint, *"Or click the map, or drag the pin, to fill in the two numbers above."*, inside
  the hidden wrapper so it appears only with the map. The existing JS-free hint (copy from
  openstreetmap.org) stays.
- The map keeps Leaflet's default keyboard handling (focusable container, arrows pan, `+`/`-`
  zoom). The pin is `draggable: true, keyboard: false`: a focusable marker that does nothing on
  Enter is noise, and the inputs already do what a keyboard user needs. No `aria-hidden` on the map,
  because its zoom links are focusable and `aria-hidden` over focusable content is an a11y fault.
- **The map never submits the form.** Leaflet's controls are `<a role="button">`, never `<button>`
  (which inside a `<form>` would default to `type="submit"`). The controller calls no `submit()`
  (AC-10), and Enter on the focused map container is not a submit trigger (only inputs and buttons
  are). Hand-check AC-14(8).
- **Touch:** one-finger drag on the map pans the map, not the page. The map height is
  `min(18rem, 45vh)`, so the page is still scrollable beside and below it.
  `ponytail:` no gesture-handling plugin. Add one if owners report being trapped on mobile.

**D9 — Build guards (ADR-0027 d.7, a fourth time).** `docker/php/Dockerfile`'s `ls` gains
`public/assets/controllers/pin_picker_controller-*.js`. `deploy.yml` adds the pattern
`'/assets/controllers/pin_picker_controller-[A-Za-z0-9_-]*\.js:javascript'` to the **existing**
`/places` loop. That is one line. The place form itself is behind login, so the fetch reads a public
page's importmap. App controllers are listed in every page's importmap (`/login` names
`search_controller`, `/places` names `places_map_controller`). T6 confirms with
`curl -s localhost:8080/places | grep -o 'pin_picker_controller-[^"]*'` in dev, and falls back to
`/login`'s block if `/places` does not name it.

**D10 — ADR impact: no new ADR.** Nothing here is a decision with alternatives worth recording. The
picker applies three existing decisions. Two dated amendments:
- **ADR-0038:** *Amendment (directory-pin-picker)*. There is a second Leaflet consumer, on the
  owner's form. It uses the same `/tiles` cache, attribution and `divIcon` rules, and adds no new
  data flow (owners' browsers talk only to muzbar.com). The tile constants are copied, not shared
  (D7). The picker writes fixed-point coordinates (`toFixed(6)`) for the same reason the bbox does.
- **ADR-0027:** one line in the 2026-12-10 amendment's list (or a new dated line): there is a fourth
  app controller, `pin_picker_controller`, with its `ls` and its fetch.

**D11 — Nothing else moves.** There is no CSP in the app or nginx today (checked), so nothing to
widen for tiles or Leaflet. Umami is unaffected: no navigation, no new URL, and tile requests are not
page views. There is no change to the erasure list (no new data), to `/places`, or to `/places/{id}`.

## Domain layer (pure PHP)

- **Aggregate / entity changes:** none. `ServiceProvider` and its D-6 invariant are untouched.
- **Value objects:** none new. `GeoPoint` is unchanged and remains the only parser.
- **Domain events:** none.
- **Ports (interfaces):** none.

## Application layer

- **Command/Query:** none. `RegisterServiceProvider` / `ReviseServiceProvider` are unchanged and
  still take `latitude`/`longitude` as raw strings.
- **Handler:** none.
- **Idempotency:** n/a. The picker writes nothing. A save is the existing POST.

## Infrastructure layer

- **Persistence:** none.
- **HTTP / UI:**
  - `Form/ServiceProviderFormType.php`: the `latitude` and `longitude` `attr` arrays each gain
    `data-pin-picker-target` (`latitude`/`longitude`) and `data-action: 'change->pin-picker#sync'`.
    The attributes go in the **type's** `attr`, not in a `form_row` override, which would replace
    `step`/`min`/`max`/`inputmode` (AC-2).
  - `templates/directory/form.html.twig`: the existing `fieldset.place-form-point` gains
    `data-controller="pin-picker"` and the default value
    (`{{ {lat: 59.3293, lng: 18.0686, zoom: 11}|json_encode }}`, the `/places` literal copied).
    After the two rows comes
    `<div class="pin-picker" data-pin-picker-target="map" hidden><p class="place-form-help">…hint…</p><div class="pin-picker-map"></div></div>`.
    Leaflet mounts on the inner `.pin-picker-map`, so the hint is not wiped by Leaflet. The controller
    finds that element with `this.mapTarget.querySelector('.pin-picker-map')`.
  - `assets/styles/_directory.scss`: `.pin-picker-map { height: min(18rem, 45vh); }` plus the
    attribution-link contrast rule `.places-map` already has (shared selector).
  - `assets/controllers/pin_picker_controller.js`: D2–D8, about 100 lines.
- **Async / schedule:** none.
- **External:** OSM tiles through the existing nginx `/tiles` cache. No change.
- **DI wiring:** none.

## Interface boundary & input contract

- **The controller's contract** is D2's markup: two input targets, one map target (hidden in the
  HTML), one `default` value `{lat: number, lng: number, zoom: integer}`. Missing targets are a
  developer error (Stimulus throws on `this.latitudeTarget`). That is acceptable: the functional test
  pins the wiring.
- **What it writes:** `input.value = n.toFixed(6)` for both inputs, on click and `dragend` only.
- **What it reads:** both inputs' `.value` on `connect` and on `change`, judged by D5.
- **The server contract is unchanged:** the POST body's `service_provider_form[latitude|longitude]`
  strings, parsed by `GeoPoint::fromInput()`. Every refusal keeps its message and its 422.

## Data & migrations

- None.

## Test plan

- **Domain unit:** none (no Domain change). `GeoPointTest` already covers `57.708900`-style input.
  T8 adds one data row for `-0.000000` and `0.000004` if they are not already there.
- **Unit scan (`PinPickerScanTest`, copying `PlacesMapScanTest`'s shape):** AC-7…AC-13. Strip
  comments first and assert a non-trivial read. AC-12 extracts `GeoPoint`'s pattern with a regex
  over `GeoPoint.php` and asserts the controller contains it. AC-13 reads the Dockerfile and
  `deploy.yml` (skipped inside the dev container, where they are outside `src/`).
- **Functional (`PinPickerFormTest`, DAMA):** AC-1…AC-6, with DomCrawler on the rendered pages
  (attribute presence, document order, `hidden`, JSON-decoded default value). AC-5 posts through the
  real form and reads the row back.
- **Hand-checks:** AC-14 (1)–(13) in Chromium against dev with the real nginx tile proxy.
- **Mutations for `/verify`** (each run and recorded in the commit message; the catcher is named):

| # | Mutation | Caught by |
|---|---|---|
| (a) | `String(lat)` / template literal instead of `toFixed(6)` | AC-9 scan; AC-14(12) |
| (b) | `toFixed(5)` or `toFixed(7)` | AC-9 scan (literal `toFixed(6)`) |
| (c) | drop `.wrap()` | AC-9 scan |
| (d) | `L.Icon.Default` / default `L.marker` icon | AC-8 scan |
| (e) | `TILES` pointed at `https://tile.openstreetmap.org/…` | AC-8 scan + `PlacesMapScanTest` asset scan |
| (f) | remove the `stimulusFetch: 'lazy'` marker | AC-7 scan |
| (g) | add an `input` listener (search-as-you-type style sync) | AC-11 scan |
| (h) | add a `fetch(` or `navigator.geolocation` | AC-10 scan |
| (i) | `this.element.closest('form').requestSubmit()` after a click | AC-10 scan; AC-14(8) |
| (j) | JS grammar replaced by `Number.isFinite(Number(v))` | AC-12 scan; AC-14(5) with `1e1` |
| (k) | `GeoPoint`'s pattern changed (e.g. `{1,4}`) without the controller | AC-12 scan |
| (l) | drop `data-pin-picker-target` from the latitude attr | AC-1 |
| (m) | move the targets into `form_row(form.latitude, {attr: {...}})` | **Equivalent** — `FormRenderer` merges `attr` (`array_replace`), nothing is lost. Premise corrected at implement |
| (n) | remove `hidden` from the map container | AC-1 |
| (o) | initial view without the validity check (`setView([Number(lat), …])`) | AC-14(7) only (NaN → Leaflet throws). **Hand-check is the only catcher**, recorded as such |
| (p) | `pin-picker` wiring also added to `places.html.twig` | AC-6 |
| (q) | Dockerfile `ls` line removed / `deploy.yml` pattern removed | AC-13 |
| (r) | `sync` pans and zooms (`setView(point, 15)`) instead of `panTo` | AC-14(4) only (zoom kept). Hand-check |

## Risks / open questions

- **Risk 1 — The JS grammar copy can drift from `GeoPoint`.** AC-12 pins the pattern. The ranges
  (90, 180) are literals in both files and are asserted present, not equal-by-meaning. A future
  `GeoPoint` change (say, accepting a decimal comma) must update the controller in the same PR, and
  the scan will say so.
- **Risk 2 — Reuse inside a Live Component (`listing-location`).** The listing form is a Live
  Component (`ListingForm`). Its model binding listens for `input`/`change`, so a value written by
  the picker without an event would be reverted by the next morph. The picker also lives inside the
  morphed DOM, so a morph may reconnect it. **Not this slice's problem**: `listing-location` decides
  whether `setPin` dispatches `change` (one line) and where the fieldset sits relative to the
  morphed Details. It is recorded here so that slice does not rediscover it.
- **Risk 3 — Owners' tile traffic** goes through the same cache and the same one IP (ADR-0038's
  ceiling). Owners are few next to visitors, so this is negligible.
- **Q1 — Zoom on a filled form.** **Recommend: 15** (a street block, enough to correct a pin by a
  building). Owner may prefer 17 (the "Open in OpenStreetMap" link's zoom).
- **Q2 — Default view on an empty form.** **Recommend: the `/places` default, Stockholm 59.3293,
  18.0686, zoom 11** (directory-map Q3), copied as a literal. Alternative: a country-level view
  (zoom 5) so an owner outside Stockholm is not "in the wrong city". The fixture places are in
  Gothenburg, which may argue for zoom 5 or 6.
- **Q3 — The hint text.** **Recommend:** keep the JS-free *"Right-click the spot on
  openstreetmap.org → Show address…"* line as is, and add the map-only *"Or click the map, or drag
  the pin, to fill in the two numbers above."* inside the hidden wrapper. Alternative: hide the
  OSM line when the map loads (one more DOM touch). Not recommended: it is still true and still
  useful.

# Task List: directory-pin-picker

> Ordered, small tasks in DDD canonical order. Each should be reviewable in < 5 minutes and is one
> commit on `feature/directory-pin-picker`. Run `make check` before each commit. Check off as you go.

**Status:** Approved by owner 2026-12-11 — recommended defaults (Q1 zoom 15, Q2
Stockholm z11, Q3 keep the OSM hint and add a map-only hint).

**Rules for the whole slice:**
- **No PHP under `Domain/` or `Application/` changes.** No route, handler, controller, migration
  or port. The form POST stays the only write path. `GeoPoint::fromInput()` stays the only parser.
- The picker writes inputs with `toFixed(6)` of a `wrap()`ped point, and never with `String()` or a
  template literal.
- No `input`/keystroke listener, no `fetch`, no `submit()`/`requestSubmit()`, no geolocation.
- Tiles only from `/tiles/{z}/{x}/{y}.png`. Pins are `L.divIcon`, never `L.Icon.Default`.
- Target attributes go in the form type's `attr`, never a `form_row` `attr` override.

## Decisions & prerequisites
- [x] **T0:** Dated amendments, with no code. ADR-0038: a second Leaflet consumer on the owner's
      form, the same tiles, constants copied (plan D7), fixed-point writes. ADR-0027: a fourth app
      controller with its `ls` and fetch. No new ADR (plan D10).

## Domain
- (none, by design: plan D1)

## Application
- (none, by design: plan D1)

## Infrastructure
- [x] **T1:** `ServiceProviderFormType`. Add `data-pin-picker-target` and
      `data-action: 'change->pin-picker#sync'` to the latitude and longitude `attr` arrays, keeping
      every existing attribute.
- [x] **T2:** `directory/form.html.twig`. Add the controller and default value on
      `fieldset.place-form-point`, then the hidden `div.pin-picker[data-pin-picker-target="map"]`
      with the map-only hint and the inner `div.pin-picker-map`, after the two rows (plan, HTTP/UI).
      `_directory.scss` gets `.pin-picker-map` height and the attribution contrast rule.
- [x] **T3:** `assets/controllers/pin_picker_controller.js`, part 1. Lazy marker, docblock (contract
      D2; names its twins `places_map_controller.js` and `GeoPoint::parse()`), Leaflet load with
      hidden-on-failure, map and tiles and attribution (D7), initial view (D6), `disconnect`.
- [x] **T4:** Same controller, part 2. `setPin` (click and `dragend` → `wrap()` → `toFixed(6)` into
      both inputs, no pan; D3), `sync` on `change` (D5 grammar → move pin and `panTo`, or remove
      pin; D4), and the `ponytail:` notes (D7 module extraction, D8 gesture handling).
- [x] **T5:** Run `importmap` and `asset-map` checks in dev. `debug:asset-map | grep pin_picker`
      lists it, and `curl -s localhost:8080/places | grep -o 'pin_picker_controller-[^"]*'` finds it
      (else try `/login`; plan D9).
- [x] **T6:** `docker/php/Dockerfile` `ls` gains `public/assets/controllers/pin_picker_controller-*.js`.
      `deploy.yml` adds the pattern to the existing `/places` loop (or `/login`'s block, per T5).

## Tests (qa)
- [x] **T7:** `tests/Unit/Infrastructure/Directory/PinPickerScanTest.php`. AC-7…AC-13 (copy
      `PlacesMapScanTest`'s comment stripping and non-vacuous read). AC-12 extracts `GeoPoint`'s
      pattern from `GeoPoint.php`. AC-13 is skipped inside the dev container.
- [x] **T8:** `tests/Functional/Directory/PinPickerFormTest.php`. AC-1…AC-6 (wiring, order,
      `hidden`, default JSON, attrs kept, edit values, the 422 with `57,7`, the `toFixed(6)`-shaped
      save, no cross-wiring with `/places`). Add `GeoPointTest` rows for `-0.000000` and `0.000004`
      if absent.
- [x] **T9:** Mutations (a)–(r) from the plan's table, each run and recorded in the commit message.
      Then AC-14 (1)–(13) in Chromium against dev with the real nginx proxy. (o) and (r) are
      hand-check-only catchers. Say so.

## Docs
- [x] **T10:** `CLAUDE.md`: a status entry and a short *pin picker* footgun block: the map suggests,
      the form decides; `toFixed(6)` of `wrap()`; the JS grammar mirrors `GeoPoint` (change both);
      targets in the type's `attr`; `ls` and fetch; Risk 2 for `listing-location`.
      `docs/roadmap.md`: tick 3b. `FORboehpyk.md` chapter: an enhancement that writes into the form,
      never past it; why `"5e-7"` would have been a confusing refusal; copying ten lines versus a
      third guarded asset.

## Verify
- [x] **T11:** `/verify` → reviewer PASS, AC-1…AC-14 checked, `make test` twice, CI-mode run
      (`php -d zend.assertions=-1 vendor/bin/phpunit`) green.

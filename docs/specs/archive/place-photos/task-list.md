# Task List: place-photos

> One commit each on `feature/place-photos`, reviewable in under five minutes, `make check` before each. The agent is in
> brackets. Commits that must land together say so.

- [x] T0 [domain-modeler, owner reviews]: dated amendments to ADRs 0036, 0038, 0042, 0044 and 0047 (plan D12). No new ADR.

## Domain [domain-modeler]
- [x] T1: `Photo`, `InvalidPhoto` (copies; the docblocks name the twins).
- [x] T2: `Photos` (`MAX = 10`, `withCover()` returns `$this` for the current cover), `TooManyPhotos`, `PhotoNotFound` (D-26).
- [x] T3: `ServiceProvider`: the four photo methods and `photos()`; class docblock D-26 to D-29. **Lands with T5 and T6**: an unmapped property is
      uninitialised on every loaded place.
- [x] T4: port `PhotoFiles`.

## Persistence [symfony-dev]
- [x] T5: `ServiceProviderPhotosType` and its registration.
- [x] T6: mapping and migration, default kept; `make migration.make` empty afterwards (AC-24).

## Application [domain-modeler]
- [x] T7: `PlacePhotoFiles` as `PhotoFiles` with its alias [symfony-dev], first, so that no handler lacks its adapter.
- [x] T8: `AddPhoto` and handler; at the call site: why the place is loaded after `keep()`, and why a conflict does not discard (plan D2, D3).
- [x] T9: `RemovePhoto`, `MakePhotoCover` and handlers.
- [x] T10: `RemovePhotoAsModerator` and handler.

## Infrastructure [symfony-dev]
- [x] T11: `PlacePhotoFiles`: `directory()`, `keysInUse()` (`MediaReferences`), the `place_photo()` Twig function.
- [x] T12: `DirectoryPersonalData`: transaction, lock, files, rows; the comment names M-4 and says why it is inverted (plan D11).
- [x] T13: `photos` in `findPublished()`, `findOwned()`, `ownedBy()`, `findForAdmin()`.
- [x] T14: the subselect in `published()`, with the measurement in its comment (plan D8).
- [x] T15: rename the limiter to `photo_upload`, its reasons in the file updated for both contexts; `ListingPhotoController` and its test follow.

## UI [symfony-dev]
- [x] T16: `_photo_gallery.html.twig` and `_photo_manager.html.twig` out of the listing templates; neutral CSS class names; three test selectors. **No visible change.**
- [x] T17: `PlacePhotoFormType`, `PlacePhotosController`; `photoForm` in `MyPlacesController::page()`; the manager above the place form.
      `/my-places/new` says "Save the place first, then add its photos and rooms."
- [x] T18: gallery and `og:image` on the public page.
- [x] T19: cover and placeholder on `/places` cards, cover on "Your places"; SCSS. No JavaScript.
- [x] T20: photos and the remove action on the admin place page, with the "Take down keeps the files" sentence.

## Tests [qa]
- [x] T21: Domain unit tests (AC-1 to AC-3).
- [x] T22: handler order, refusals and files (AC-21, AC-22); schema (AC-24).
- [x] T23: conflicts on every path (AC-19, AC-20).
- [x] T24: owner page, wall and shared limiter (AC-4 to AC-11); place form selectors in the existing tests.
- [x] T25: public pages, `/places`, budgets and privacy (AC-12 to AC-15).
- [x] T26: admin, erasure, sweep (AC-17, AC-18, AC-23).
- [x] T27: mutations of the plan's test plan; suite twice; CI-mode run (AC-25).

## Close
- [x] T28 [owner + devops]: hand checks on dev: 10 parallel uploads, JavaScript off, keyboard and screen reader, a phone with the card strip, layout shift; `EXPLAIN` of `/places`
      recorded in ADR-0038 (AC-16).
- [x] T29 [devops]: docs/infrastructure.md: rehearsal step 5b with `places/` in **both** queries, disk figures, places in the erasure runbook, the deploy note (migrate first).
- [x] T30: rules. `directory.md` (D-26 to D-29; load after `keep()`; a conflict is not proof; `$photos` replaced, never mutated; two forms on the edit page), `directory-map.md` (why `photos` is not in the outer select
      list), `media.md` (limiter name and scope; three owners; the sweep bullet names `places/`), `moderation.md`, `erasure.md` (`DirectoryPersonalData`), `listing.md` or `frontend.md` (the shared partials), `testing.md` if a new trap was met.
- [x] T31: the roadmap tick for 5f; CLAUDE.md status "Images are in progress (5g–5i left)"; `docs/history.md`; `FORboehpyk.md` (same feature, other guard: queue at the door or be told to try again; an exception that sounds like proof;
      ten photos a page never shows still cost it a trip to disk).
- [x] T32: `/verify` → reviewer PASS, every AC checked. **PASS on the first round, 2026-12-26.**
- [x] T33 [owner]: listing-photos is live (or both go together, Q3); make room on the disk; back up database then media; migrate and deploy; add a photo to a real place **and keep it**; share the page; record disk use; run
      `muzbar:media:sweep --dry-run` and see `places:` in it (AC-26).

> **T28 and T33 closed by the owner on 2026-12-26** after checking the feature on the box. No separate result was recorded for each check.

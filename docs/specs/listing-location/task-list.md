# Task List: listing-location

> Ordered, small tasks in DDD canonical order. Each is one commit on `feature/listing-location`,
> reviewable in < 5 minutes. `make check` before each commit. **Approved 2026-12-11** (Q1–Q5 = the recommended defaults)
> (feature-spec) — written for the recommended defaults.

## Domain
- [x] T1: `Listing\ValueObject\Location` + `Listing\Exception\InvalidLocation` (D1–D3): `GRID_DEGREES`,
      `MAX_INPUT_LENGTH`, `fromInput()`, `optional()`, `fromStored()` (`@internal`), accessors,
      `equals()`. Docblock names its twin `Directory\ValueObject\GeoPoint` (and vice versa — one
      docblock line in `GeoPoint.php`). With `LocationTest` (AC-1…AC-4) in the same commit.
- [x] T2: `Listing` — two private `?float` fields, `?Location $location` as the last, required
      parameter of `draft()` and `revise()` (assigned after every check), `location()`, the
      LOCATION CONTRACT docblock (L-34, L-35). Update every call site in the same commit
      (`ListingFactory` gains `->locatedAt(string, string)`, default none; ~44 `draft(`/`revise(`
      calls pass `null`). `ListingTest` cases for AC-6…AC-8.

## Application
- [x] T3: `DraftListing`/`ReviseListing` gain `latitude`, `longitude` (no defaults); both handlers
      build `Location::optional()` inside the closure and pass it; `@throws InvalidLocation`.
      Update callers in the same commit: `SellController` (temporarily `''`, `''`),
      `SeedSearchBenchmarkCommand` (`''`, `''`), and the handler tests listed by
      `grep -rln "new DraftListing(\|new ReviseListing(" src tests`.

## Infrastructure
- [x] T4: Mapping — two nullable `float` fields in `Listing.orm.xml` with the D5 comment.
- [x] T5: Migration via `make migration.make`, then hand-add `chk_listing_listing_location_pair`;
      run `make migrate` and **`make migration.make` again → "no changes"** (the CHECK is not
      re-diffed) and `schema:validate`. Record both in the commit message.
- [x] T6: `DbalSellerDrafts` — `COLUMNS` and `findPublished()` select both columns; `DraftRow`/
      `PublicRow` gain `latitude`/`longitude: ?float`.
- [x] T7: Form — `ListingFormData` + `ListingFormType` fields (copied from `ServiceProviderFormType`,
      `finishView` `type = number`); `SellController` forwards them on both POSTs, pre-fills edit from
      the `find()` row, maps `InvalidLocation` to `$e->coordinate()`.
- [x] T8: `ListingForm.html.twig` — the location fieldset with the pin picker after Details,
      `data-live-ignore` on the map wrapper, help text (AC-15); SCSS only if the hand-check needs it.
- [x] T9: `pin_picker_controller.js` — `setPin` dispatches bubbling `change` on both inputs under a
      `writing` flag; `sync` returns first while `writing`; header contract updated (D8).
- [ ] T10: `listing/show.html.twig` — the `listing-location` line (AC-16).

## Tests (qa)
- [ ] T11: Domain — `LocationTest` completeness against mutations (a)–(g); `ListingTest` (h)–(j);
      the grammar scan (AC-5) — a case in `PinPickerScanTest` reading `Location.php`.
- [ ] T12: Integration — handler row values + reflection no-defaults (AC-9, mutation (k));
      `ListingLocationSchemaTest` (AC-11, mutation (r)).
- [ ] T13: Functional — `/sell` and edit (AC-12, AC-13 incl. "save unchanged keeps it", mutation (l));
      `ListingFormComponentTest` morph keeps the coordinates within the budgets (AC-14);
      `PublicListingTest` (AC-16, mutations (m), (n)); the privacy scan (AC-10).
- [ ] T14: Scans — `PinPickerScanTest` for the dispatch and the guard (AC-17, mutations (o), (p));
      a template scan for `data-live-ignore` (AC-18, mutation (q)). Run every mutation (a)–(r) by
      hand and record which test killed it (AC-22). `make test` twice in a row.
- [ ] T15: Hand-check AC-20 (1)–(6) in Chromium; record in the PR.

## Docs
- [ ] T16: `/adr` → ADR-0039; amendments to ADR-0007, ADR-0019, ADR-0027, ADR-0038 (technical plan
      §ADR). CLAUDE.md: status line + a short "Listing location" footgun block (blank = clear covers
      the location; `data-live-ignore` + dispatched `change` for a Stimulus writer inside a Live
      Component; never store or log the pin; `floor` drifts). Roadmap item 4 ticked.
      `FORboehpyk.md`: the slice's story.

## Verify
- [ ] T17: `/verify` → reviewer PASS, all ACs checked, docs updated.

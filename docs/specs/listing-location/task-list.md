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
- [x] T10: `listing/show.html.twig` — the `listing-location` line (AC-16).

## Tests (qa)
- [x] T11: Domain — `LocationTest` completeness against mutations (a)–(g); `ListingTest` (h)–(j);
      the grammar scan (AC-5) — a case in `PinPickerScanTest` reading `Location.php`.
- [x] T12: Integration — handler row values + reflection no-defaults (AC-9, mutation (k));
      `ListingLocationSchemaTest` (AC-11, mutation (r)).
- [x] T13: Functional — `/sell` and edit (AC-12, AC-13 incl. "save unchanged keeps it", mutation (l));
      `ListingFormComponentTest` morph keeps the coordinates within the budgets (AC-14);
      `PublicListingTest` (AC-16, mutations (m), (n)); the privacy scan (AC-10).
- [x] T14: Scans — `PinPickerScanTest` for the dispatch and the guard (AC-17, mutations (o), (p));
      a template scan for `data-live-ignore` (AC-18, mutation (q)). Run every mutation (a)–(r) by
      hand and record which test killed it (AC-22). `make test` twice in a row.
- [x] T15: Hand-check AC-20 (1)–(6) in Chromium; record in the PR. **Done 2026-12-12, all green**
      (Playwright Chromium, dev stack, no console errors): (1) click → `59.349843, 18.215332`, map pane
      untranslated; (2) category morph 200 → inputs, pin, map (288 px, tiles) intact; (3) saved → edit
      shows `59.35, 18.2`, pin centred; (4) wheel out, drag → `51.399206, -8.085938`, morph keeps it,
      saved `51.4, -8.1` (row checked); (5) Leaflet requests aborted → map hidden, typed
      `57.699124, 11.947380` saved as `57.7, 11.95`; (6) place form click → no pan, draft saved with
      the exact `59.319572, 17.921448` (Directory does not snap). Note: at the edit page's zoom a
      drag stays inside one 0.05° cell — snapping, not a bug.

## Docs
- [x] T16: `/adr` → ADR-0039; amendments to ADR-0007, ADR-0019, ADR-0027, ADR-0038 (technical plan
      §ADR). CLAUDE.md: status line + a short "Listing location" footgun block (blank = clear covers
      the location; `data-live-ignore` + dispatched `change` for a Stimulus writer inside a Live
      Component; never store or log the pin; `floor` drifts). Roadmap item 4 ticked.
      `FORboehpyk.md`: the slice's story.

## Verify
- [x] T17: `/verify` → reviewer PASS 2026-12-12 first time; all ACs checked, docs updated. MINOR fixed: the grid sweep now covers every longitude cell.

## Mutation record (T14, AC-22) — each applied by hand, targeted tests run, reverted

| # | Killed by |
|---|---|
| (a) no snap | `LocationTest::testSnapsThePinToTheGrid`; `ListingLocationHandlersTest` row values; `ListingLocationFormTest` (26 tests) |
| (b) range after snap | `LocationTest::testChecksTheRangeBeforeSnappingNeverSnapsToTheEdge` (lat `#0,#1`, lng `#2,#3`) |
| (c) `floor()` | `LocationTest` snap table + sweep; handler/form row tests (27 tests) |
| (d) outer `round` dropped | `LocationTest::testEveryGridPointSnapsToItself`, snap table; `ListingTest` revise replace/clear |
| (e) `+ 0.0` dropped | `LocationTest::testASmallNegativeSnapsToZeroNeverNegativeZero` |
| (f) half pair to null | `LocationTest` half-pair table; `ListingLocationFormTest` 422s; `ListingLocationHandlersTest::testAHalfPairOnDraft...` |
| (g) grammar relaxed | no `/D`: `LocationTest` trailing-newline + `PinPickerScanTest::testLocationCopiesGeoPointsGrammar...`; `is_numeric`: `LocationTest` hostile table (15); `/u`: the AC-5 scan only |
| (h) revise keeps on null | `ListingTest` clear case; `ListingLocationFormTest::testClearingBothInputsOnEdit...`; handler clear case |
| (i) assign before checks | `ListingTest::testARefusedReviseLeavesTheLocationUnchanged` (only catcher) |
| (j) publish requires location | `ListingTest` AC-8 case plus 70 listing/publish tests (every fixture without one) |
| (k) default on a command's coordinates | `ListingLocationHandlersTest::testTheCommandsCoordinateParametersHaveNoDefault` (a default on `$longitude`; a default on `$latitude` alone is not a mutation — PHP makes it required again) |
| (l) no edit pre-fill | `ListingLocationFormTest::testTheEditPageIsPrefilled...`, `testSavingTheEditPageUnchangedKeepsTheLocation` (4 areas incl. whole degree); `find()` omitting the columns likewise |
| (m) read/template drops the area | `PublicListingTest::testALiveListingWithALocation...`, `testTheAreaPrints...` (5) |
| (n) `mlat`/`mlon` or zoom 17 | `PublicListingTest::testALiveListingWithALocation...`, `testTheAreaPrints...` |
| (o) no `change` dispatch | `PinPickerScanTest::testSetPinAnnouncesBothWritesAsABubblingChange...` |
| (p) no `writing` guard in `sync` | `PinPickerScanTest::testSyncReturnsFirstWhileTheControllerIsWriting` |
| (q) `data-live-ignore` removed | `ListingFormLocationScanTest` (2) + `ListingLocationFormTest::testTheRenderedMapWrapperIsLiveIgnored...` |
| (r) CHECK dropped (dropped on `muzbar_test`, restored) | `ListingLocationSchemaTest` (the `pg_constraint` test and both raw-UPDATE cases) |

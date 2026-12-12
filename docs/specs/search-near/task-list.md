# Task List: search-near

> Ordered, small tasks in DDD canonical order. Each is reviewable in < 5 minutes and is one commit on
> `feature/search-near`. Run `make check` before each commit. Check off as you go.
> **Do not start before the owner answers Q1–Q6** (feature-spec).

## Domain
- [x] T1: `Search\ValueObject\Near` — `fromRequest()` (copied grammar, range before snap, snap,
  `+ 0.0`, radius allow-list, never throws), accessors, `haversineBound()`; docblock names its twin
  (`Location`) and S-21/S-22. With `NearTest` + `NearMirrorTest` (AC-1–AC-4).
- [x] T2: `FilterRequest::parse(…, array $near)` (no default) + `near()`; `FacetedQuery` carries it
  independently of the schema; `SearchPort` docblock gains S-22. Update every `parse()` caller in
  `src/` and `tests/` (mechanical). Tests in `FilterRequestTest`/`FacetedQueryTest`.
- [x] T3: `AlertCriteria` — `fromQuery(…, array $near)` (no default), N-12 canonical form, `near`
  appended after `q`, `droppedFrom()` `near` kind; shape-table docblock. With `AlertCriteriaTest`
  (AC-17, AC-18 incl. Q0's literal, droppedFrom).

## Application
- [x] T4: `BrowseListings` + handler and `SubscribeToSearch` + handler gain `near` (no default);
  phpdoc `dropped` unions gain `'near'`.

## Infrastructure
- [x] T5: `PostgresSearch::matching()` — D4's clause after price, never omitted, D10's `ponytail:`;
  class + `hit()` docblocks. With `BrowseNearTest` (AC-5–AC-9, incl. 10 km and antimeridian) and the
  `SearchHitTest` near case.
- [x] T6: `BrowseParameters` — `near` in `fromArray()`, `wellShaped`, `survivingOf()` (`%.2F`, int km);
  `SearchCriteriaForNotification::resolve()` and `AlertCriteriaType` pass it.
- [x] T7: `BrowseController` + `browse.html.twig` — `near`/`radii` vars, `searchParams.near`, D9's
  `carried` in all eight links, the Near fieldset, the hidden locate button. With
  `BrowseNearPageTest` (AC-10–AC-14, AC-16).
- [x] T8: `SearchAlertController` — pass `near`; `description()` "Within … km of …";
  `pausedReason()` `near` arm. With `SubscribeToSearchTest`/`PausedAlertTest`/`SearchAlertListTest`
  near cases (AC-19–AC-21) and the `AlertMatchTest` near case (AC-22).
- [x] T9: `search_controller.js` — `locate` target + `locateTargetConnected()`, `locate()` (snap,
  `toFixed(2)`, `update()`), near inputs submit-only and in `fieldValues()`. `SearchUiScanTest`
  assertions (AC-15). No Dockerfile/deploy change (D8) — confirm in review.

## Benchmark
- [x] T10: `SeedSearchBenchmarkCommand` — hash-derived locations (never `mt_rand`), `B10` URLs;
  `SeedSearchBenchmarkTest` (AC-23: B10 present, ~80 % located, B1 URLs stable for a seed).
- [x] T11: `bench/search.js` B10 body check; docs/infrastructure.md §*Search: latency benchmark*
  lists B10 and the near watch item.

## Tests (qa) / proof
- [x] T12: Mutation pass (a)–(t) — each run, each killed by the named test (AC-26); local B10 run
  (iteration only); `make test` twice in a row (Redis state).
- [x] T13: Hand-check AC-27 (1)–(5) in Chromium; record in the PR.
  *2026-12-12, Playwright Chromium against the dev stack:* (1) geolocation granted at
  59.334567, 18.071234 → inputs `59.35` / `18.05`, **one** `/browse` request carrying only the snapped
  values, address bar `near[lat]=59.35&near[lng]=18.05&near[km]=25` ✔ (2) a PERMISSION_DENIED from the
  API (headless cannot click "Block") → status "Your location is not available. Enter coordinates
  instead.", inputs empty, no request ✔ (3) JS off → **first run FAILED: the `hidden` button was
  visible** (`button { display: inline-flex }` beat the UA's `[hidden]`); fixed globally in
  `_base.scss` (`[hidden] { display: none !important; }`, pinned by `PublicLayoutTest`, mutation
  bites); re-run: button hidden, typing + "Apply filters" → `data-search-url` snapped, 50 selected ✔
  (4) typing both coordinates sends nothing; changing the radius → one debounced request ✔ (5) signed
  in, a 0-result near page → subscribe → `/alerts`: "Within 50 km of 40.35, -30.05 · “zzzneartest”",
  not paused ✔. No console errors.

## Docs
- [x] T14: ADR-0040 (`/adr`) + amendments to ADR-0023, 0026, 0028, 0033, 0039; CLAUDE.md status block +
  "Search near" footguns; FORboehpyk.md chapter; roadmap item 5 annotated (ticked only after AC-24).

## Verify
- [ ] T15: `/verify` → reviewer PASS, AC-1–AC-23 and AC-25–AC-27 checked; **AC-24 (box benchmark)
  after deploy, logged** (Q6).

# Task List: admin-moderation

> Ordered, small tasks in DDD canonical order. Each is one commit on `feature/admin-moderation`.
> Run `make check` before each commit. ADR-0042 is written at T0, amendments with the code they describe.

## ADR
- [x] T0: `/adr` ADR-0042 (D1–D9) + amendments ADR-0005, ADR-0019, ADR-0021, ADR-0036, ADR-0006.

## Domain
- [x] T1: `ListingStatus::TakenDown` + `label()`; `ProviderStatus::TakenDown` + `label()`.
- [x] T2: Exceptions `ListingTakenDown`, `ServiceProviderTakenDown`; factories `cannotTakeDown()` on both
      `*NotPublished`.
- [x] T3: `Listing`: `$takenDownAt`, `takeDown()`, `reinstate()`, `takenDownAt()`; L-37 in `publish()` and
      `withdraw()`; docblock L-36…L-38.
- [x] T4: `ServiceProvider`: the same, D-23…D-25; D-17/D-11 docblock notes.
- [x] T5: `ListingRepository::saveModeration()` on the port (docblock: claim, never `save()`, inside `holdSteady()`).

## Application
- [x] T6: `TakeDownListing`/`ReinstateListing` + handlers (holdSteady, claim, `bool`).
- [x] T7: `TakeDownServiceProvider`/`ReinstateServiceProvider` + handlers.

## Infrastructure
- [x] T8: Migration (`taken_down_at` × 2) + both `*.orm.xml`; `make migration.make` diffs nothing after.
- [x] T9: `DoctrineListingRepository::saveModeration()` (copy `saveRenewalReminder()`).
- [x] T10: `DbalPlaces::forAdmin()`/`findForAdmin()`; `DbalAdminListings` (Clock-bound `:now`).
- [x] T11: Owner side — `SellController`/`MyPlacesController` map the `*TakenDown` refusals (422), hide
      "Save and publish"; `forSeller()` returns the enum; `drafts`/`mine` templates use `label()`, no controls.
      *(Done as a `statusLabel` key beside the string `status` in `DbalSellerDrafts` — the string is read by
      `ListingForm` and three templates, so switching it to the enum was a wider diff for no gain.)*
- [x] T12: `PlaceAdminController` + `templates/directory/admin/{index,show}`.
- [x] T13: `ListingAdminController` + `templates/listing/admin/{index,show}`.
- [x] T14: Layout menu (Directory, Listings) + two `@source` lines in `admin.css`.

## Tests (qa)
- [x] T15: Domain unit tests (L-36…L-38, D-23…D-25, every status).
- [x] T16: Admin list/show tests (filters, hostile shapes, budgets, menu, links, AC-12).
- [x] T17: Take-down/reinstate feature tests incl. AC-13, AC-14a/b, AC-15, CSRF parity.
- [x] T18: Owner side + "non-public everywhere" additions (AC-16…AC-20) + `StatusBlindGuardsTest` case.
- [x] T19: `AdminLayoutTest` scans the two new dirs; isolation tests green; run the AC-24 mutations,
      record which test bit each.

## Verify
- [ ] T20: `/verify` → reviewer PASS, ACs checked; CLAUDE.md status + a short "Moderation" footgun block
      (D6 claim, D3 never-public, `taken_down_by` trigger), FORboehpyk.md, roadmap (unnumbered item).

## Mutation results (T19, 2026-12-21) — all 20 bit

Each applied alone, restored after; the test file(s) run and the result:
(a)(c)(d)(f)(h)(i) `ListingModerationTest` · (b)(e)(g) `ServiceProviderModerationTest` ((e) also `MyPlacesTest`) ·
(j)(k)(n)(q) `AdminListingsTest` (AC-14a, AC-14b, CSRF order, statement budget) · (l) `CategoryTreeLockTest`
(the take-down/reinstate case) · (m)(o)(r) `AdminPlacesTest` (AC-13, AC-1 with both locks removed, AC-12) ·
(p) `AdminLayoutTest` + `Functional/Admin` (`?kind[]=x` → 500) · (s) `SellPublishTest` (buttons) ·
(t) `StatusBlindGuardsTest` (the `taken_down` cases).

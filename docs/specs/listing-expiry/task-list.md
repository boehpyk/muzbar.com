# Task List: listing-expiry

> Ordered, small tasks in DDD canonical order. Each should be reviewable in < 5 minutes and is one
> commit on `feature/listing-expiry`. Run `make check` before each commit. Check off as you go.

**Status:** Approved by owner 2026-12-02 (Q1–Q9 as recommended).

**Rules for the whole slice:**
- **There is no status `Expired`, no job and no sweep.** Expired is `now > expires_at`, decided on
  every read (plan D1).
- **"Now" is the `Clock`'s, read once per request and bound as `:now`.** Never use `now()` or
  `CURRENT_TIMESTAMP` in a read (D4). The migration's backfill is the one exception (D10).
- **Live means `expires_at >= :now`, so a listing is live at its expiry second** (D3). Test both
  sides of every boundary.
- Renew uses publish's gate (`assertPublishable()`), runs inside `holdSteady()`, never moves
  `publishedAt`, and records no event.
- Catalog's guards stay blind to status **and** expiry. Never filter `ListingCategoryUsage` or
  `ListingAttributeUsage`.
- **Rebase the fixtures (T13) before the reads filter (T9, T10)**, or the suite goes red on dates.

## Decisions & prerequisites
- [x] **T0:** `/adr` → **ADR-0031** (plan D1–D13, alternatives, consequences), plus dated
      amendments to ADR-0021 (the Consequences' "status" prediction, d.9, d.10), ADR-0023 (S-19 and
      the clock scan) and ADR-0030 (L-21 now means live). No code.

## Domain — `Listing`
- [x] **T1:** In `Listing`, add the `expiresAt` property and reader, `LIFETIME_DAYS = 30`,
      `expiryFrom()`, and `publish()` setting `expiresAt` (L-29). Add `isLiveAt()` (L-30). Extract
      the private `assertPublishable()` from `publish()`, a pure refactor that must keep
      `ListingTest` green.
- [x] **T2:** `renew()` (L-31, the D7 order) + `ListingNotPublished::cannotRenew()`; `enquire()` →
      `isLiveAt()` (L-21 amended); docblock: THE EXPIRY CONTRACT.

## Application
- [x] **T3:** `RenewListing` + `RenewListingHandler` (inside `holdSteady()`, statusOf → schemaOf →
      renew → save, nothing dispatched; the D11 comment naming item 14's event shape).
      `SendEnquiryHandler` docblock line on expiry races.

## Infrastructure
- [x] **T4:** `Listing.orm.xml` gets the `expiresAt` field (with the L-29 comment: no CHECK, no
      index).
- [x] **T5:** Run `make migration.make`, then append the D10 UPDATE by hand and add the header
      comment. Migrate dev and test. Prove that a second `make migration.make` is empty. Run the
      AC-10 hand-check on the dev DB and record it in the commit message. (T4 and T5 can be one
      commit if the suite needs the column.)
- [x] **T6:** `DbalSellerDrafts`: add `forSeller()`/`find()` selecting `expires_at` and the D13
      `expired` flag (with `Clock` injected), widen `DraftRow`, and update the docblock.
      **`findPublished()` is not touched yet** (see T13).
- [x] **T7:** `SellController::renew()` (CSRF before lookup, flashes per the failure contract, 303)
      + `drafts.html.twig` (labels, "Expires on" / "Expired on", Renew form, View only when live).
- [x] **T8:** Run `SendEnquiryHandler`/`EnquiryController` against an expired listing to confirm no
      code change is needed. Update the docblocks' "one 404" lists ("expired"). This is a
      docs-only commit.

## Tests (qa) — fixtures first
- [x] **T13 (do before T9/T10):** Defuse the time bomb (AC-23). Make `ListingFactory::published()`'s
      default relative ("now − 1 h", whole seconds, UTC). Rebase the fixed-date helpers in
      `BrowseListingsTest`, `FullTextSearchTest`, `BuildsTheTextFixture`,
      `ListingPublishHandlersTest` and `SchemaDriftTest`, or freeze the clock their reads use. Make
      rendered-date assertions derive from the same instant. Add the "default published listing is
      live with ≥ 29 days left" test. The suite stays green.

## Infrastructure — the reads (after T13)
- [x] **T9:** `findPublished()` gets `AND l.expires_at >= :now` (Clock-bound). This covers the
      public page and the contact page together.
- [x] **T10:** `PostgresSearch`: inject `Clock`, read it once per `search()`, pass `$now` to
      `matching()`, add the S-19 clause, update the docblock, and add the D9 `ponytail:` comment.

## Tests (qa)
- [x] **T11:** Domain unit: AC-1…AC-6 (`ListingTest` / `ListingRenewTest`), both sides of each
      boundary, and every refusal asserting no change and no events.
- [x] **T12:** Integration: `ListingRenewHandlerTest` (AC-7, AC-8), a `CategoryTreeLockTest` renew
      case, an `EnquiryHandlersTest` expired case, a `StatusBlindGuardsTest` expired case (AC-21),
      and the AC-9 shape test.
- [ ] **T14:** Functional: `PublicListingTest` (AC-11, `MovableClock`), the contact and enquiry
      tests (AC-12, AC-13), and the new `SellRenewTest` (AC-18…AC-20, including the Sentry
      silence check).
- [ ] **T15:** Search: the `BrowseListingsTest` L1/L2 twin (AC-14), a counting clock (AC-15), the
      no-database-clock scans in `SearchIsolationTest` and `ListingIsolationTest` (AC-16), and a
      confirmation that `SearchIndexUsageTest` passes unchanged (AC-17).
- [ ] **T16:** Mutations (a)–(s) from AC-24. Run each one and record the result in the commit
      message.

## Docs
- [ ] **T17:** `docs/infrastructure.md`: the new §*Listing: `expires_at` backfill* (post-deploy
      check, rollback re-run, result log), the deploy-window paragraph now including `/browse`, and
      the stale-bench line under §*Search: latency benchmark*.
- [ ] **T18:** `CLAUDE.md` status entry, plus a short footgun block:
      - expired is a predicate, never a status or a job;
      - `:now` comes from `Clock`, never `now()`;
      - live at the expiry second;
      - **every new public reader adds the predicate**;
      - never move `published_at` on renew;
      - fixtures relative to real now;
      - guards stay blind to expiry.
      In `docs/roadmap.md`, tick item 11 with a one-line summary, and add a note to item 15 to seed
      some expired rows. Add a `FORboehpyk.md` chapter ("time is a fact you compare against", and
      the suite that would have gone red on 20 December).

## Verify
- [ ] **T19:** `/verify` → reviewer PASS, AC-1…AC-25 checked, `make test` twice, CI-mode run green.

# Feature Spec: listing-expiry

> The *what & why*. Disposable: it dies once the feature ships and its behaviour lives in tests +
> code. Make it **executable** (measurable, enumerated), not pretty. Must not contradict the
> [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `listing-expiry`, Phase 2 item **11 of 15**, the first of the two "30-day ad
  lifecycle" slices. Item 12, `listing-renewal-reminder`, is the second and is **out of scope**.
- **Bounded context(s):** **`Listing`**: the `Listing` aggregate gains `expiresAt` and `renew()`,
  `enquire()`'s L-21 narrows from "published" to "live", there is one new command, and the public
  read and "Your listings" change. **`Search`**: one predicate goes into `PostgresSearch`'s one
  matching fragment (ADR-0023's named watch item). There are **no Search Domain or Application
  changes**. **`Catalog`**: no change. Its guards stay status-blind, and now also expiry-blind (AC-21).
- **Related PRD items:** §6 (*"Active advertisements automatically expire and hide from public view
  after 30 days … renewal … extend visibility by another 30-day block"*), §3 (Individual User may
  *"renew"*), Constitution §4 (Listing owns *"gear advertisements + 30-day lifecycle"*).
- **Governing ADRs:** [ADR-0007](../../adr/0007-persistence-conventions-for-domain-aggregates.md)
  (whole-second `timestamptz(0)`, no CHECK on mapped tables),
  [ADR-0012](../../adr/0012-challenge-retention-and-recurring-background-work.md) d.2 (put in the
  Domain the part that can be wrong),
  [ADR-0019](../../adr/0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md)
  d.5 (every write of a `Listing` inside `holdSteady()`),
  [ADR-0021](../../adr/0021-listing-lifecycle-in-the-aggregate-completeness-on-public-writes-dispatch-after-commit.md)
  (L-12…L-16, required is never retroactive, one public 404, status-blind guards; **amended**),
  [ADR-0023](../../adr/0023-search-is-a-read-only-projection-over-catalog-and-listing-tables.md)
  (the one matching fragment; **amended**),
  [ADR-0030](../../adr/0030-seller-contact-relay-an-enquiry-in-listing-relayed-through-a-port-that-delivers.md)
  (L-21; **amended**), and **ADR-0031** (new, task T0).
- **Status:** Approved by owner 2026-12-02 (Q1–Q9 as recommended)
- **Date:** 2026-12-02

> **What this slice teaches, beyond the feature.**
>
> 1. **Time is a fact you compare against, not an event you wait for.** "Expired" is not a state a
>    job writes. It is `now > expires_at`, evaluated by every reader at the moment it reads. A job
>    can be late, skipped, or crashed. A comparison cannot. This is the same argument that made
>    `required` never retroactive (ADR-0021 d.2), applied in the other direction: there, a rule
>    checked only on writes cannot fire on a row nobody touches. Here, a rule checked on every read
>    cannot miss a row nobody touches.
> 2. **One clock.** "Now" comes from the `Clock` port in whole seconds and goes into SQL as a
>    **bound parameter**, never as `now()`. A test can then move time, and every reader of one
>    request agrees on the instant.
> 3. **A new door gets the old door's checks.** Renewing an expired listing makes it public again,
>    so renew passes the same L-2/L-9/L-13 gate that `publish()` does. Every listing anyone can see
>    was checked against the schema **at most 30 days ago**, which bounds staleness without a sweep.
> 4. **A test suite can hold a time bomb.** Fixtures publish at fixed November dates, so once
>    expiry exists they all go dark 30 days later. With no code change, the suite would turn red on
>    2026-12-20 or earlier. Some of it already would today.

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Lifetime** | 30 days. A domain constant (`Listing::LIFETIME_DAYS`), not configuration. | a retention window (ADR-0012: how long a row is kept) |
| **Expires at** | The last instant at which a published listing is public. Set to `publishedAt + 30 d` on every publish and to `now + 30 d` on every renew. Null exactly when the listing was never published. | `publishedAt` ("Listed on"), which renew does not move |
| **Live** | **Published and `now ≤ expiresAt`.** The only listings anyone but their seller can see. | "published", which is a *status*. An expired listing is still published. |
| **Expired** | **Published and `now > expiresAt`.** Hidden from the public page, from search and from enquiries. Its seller still sees, edits, withdraws and renews it. Not a status: no `ListingStatus` case and no stored flag. | withdrawn (the seller's choice, a status) |
| **Renew** | The seller's action on a published listing (live or expired): `expiresAt = now + 30 d`, after the same checks as publish. | publish-again (`Withdrawn → Published`), which also moves `publishedAt` |

## User story

As a **gear seller**, I want **my published listing to stay public for 30 days and to renew it from
"Your listings" with one button** so that **my gear stays findable while it is for sale, without me
re-entering anything**.

As a **gear buyer**, I want **listings nobody has renewed in 30 days to disappear from search and
their pages** so that **what I find is probably still for sale**.

## In scope

- **`expires_at timestamptz(0) NULL`** on `listing_listing`, set by the aggregate on every publish
  (`publishedAt + 30 d`) and on every renew (`now + 30 d`).
- **Expired = hidden, the moment it passes, with no job.** Three reads apply the predicate
  `expires_at >= :now`:
  - the public page `/listings/{id}`, which gives the same 404 as a draft or withdrawn listing;
  - the contact page `/listings/{id}/contact`, which uses the same read;
  - `/browse`, for its total, hits, every facet count, number stats and the text match.
- **Enquiries only about a live listing.** L-21 narrows from "published" to "live". Enquiries sent
  before expiry can still be answered and reported.
- **"Your listings"** shows, for each published listing, *"Expires on <date>"* or *"Expired on
  <date>"*, plus a **Renew** button (a POST form with a CSRF token). The *View* link appears only
  while the listing is live.
- **`POST /sell/drafts/{id}/renew`** calls `RenewListing` and redirects (303) to "Your listings"
  with a flash message.
- **The backfill:** listings already published, and withdrawn ones, get `expires_at = migration
  time + 30 d`. They do **not** get `published_at + 30 d`, which would hide them on deploy. The
  UPDATE is idempotent, and a runbook covers the post-deploy check and the rollback case.
- **The fixture time bomb is defused.** `ListingFactory::published()`'s default instant and the
  Search fixtures' clocks are relative to the real "now".

## Non-goals (explicit, hold the line)

- **No reminder mail, no token link, no cron or Scheduler.** That is item 12. Nothing here sends
  mail.
- **No status `Expired`, no job, no sweep** that writes anything when time passes (Q1).
- **No `ListingRenewed` event, and no event of any kind.** Nothing listens. Item 14 decides whether
  a renewal re-fires alerts and adds the event then (one `recordThat` line).
- **No index.** There is one more filter on rows the plans already read. Item 15's benchmark
  re-run is the proof (plan D9).
- **No stacking** of renewals and no cap. Renew is always from now (Q2).
- **No "bump".** Renew never moves `published_at`, so it never changes the newest-first order (Q5).
- **No expiry date shown to buyers** on the public page or in search hits (Q9).
- **No pruning or retention of long-expired listings.** They stay renewable forever (Q4). A
  retention or deletion window is a later decision, with GDPR erasure.
- **No renew from the edit page** and no "Save and renew" button. Renew lives on "Your listings"
  (roadmap).
- **No change to Catalog** (C-23…C-26 stay blind to status and to expiry), to `ListingPublished`'s
  payload, or to Search's Domain and Application.

## Acceptance criteria (the Definition of Done checklist)

Fixture: Ann (seller, verified) owns listing **P**, published at instant `t` (whole seconds), so
`expiresAt = t + 30 d`. Bob (verified) is a buyer. Category **Gear** is a leaf. **Clock** means the
`Clock` port: `FrozenClock` in Domain and handler tests, and `MovableClock` swapped in for the
`SystemClock` service id (with `disableReboot()`) in functional tests. "Boundary" means `expiresAt`
exactly and `expiresAt + 1 s`.

### Domain (unit, no kernel)

- [ ] **AC-1 (L-29: expiresAt is set by publish and moved by nothing else except renew)** —
      `draft()` gives `expiresAt() === null`. `publish(…, $t)` gives `expiresAt() == $t + 30 d`
      exactly, which is also `publishedAt + 30 d`. `withdraw()` leaves `expiresAt` unchanged.
      Publish-again at `$t2` sets `publishedAt = $t2` and `expiresAt = $t2 + 30 d`. `revise()`, in
      every status, leaves `expiresAt` unchanged. `publish()` on a published listing is a no-op,
      live or expired: nothing changes and no event is recorded.
- [ ] **AC-2 (L-30: live)** — `isLiveAt($expiresAt)` is true and `isLiveAt($expiresAt + 1 s)` is
      false. A draft is never live. A withdrawn listing is never live, even before its stored
      `expiresAt`.
- [ ] **AC-3 (L-31: renew)** — Ann renews P at `t + 5 d`, so `expiresAt = t + 35 d` (from now, not
      `t + 60 d`). She renews again at `t + 40 d` (expired), so `expiresAt = t + 70 d`, and P is
      live again. `publishedAt` stays `t` both times. `releaseEvents()` is empty after each renew.
- [ ] **AC-4 (L-31: refusals, checked before assignment)** — each case leaves `expiresAt`,
      `status` and `publishedAt` unchanged:
      - Bob renews P: `NotTheSeller`. This is checked first, so Bob renewing a draft also gets
        `NotTheSeller`.
      - Renewing a draft or a withdrawn listing: `ListingNotPublished`.
      - Category `Branch` or `Missing`: `CategoryIsNotALeaf` or `UnknownCategory`.
      - A stored value naming an archived option (stale): `InvalidAttributeValue`.
      - A `required` attribute without a value: `ListingIncomplete`, listing **every** missing id.
      - A dormant value (its attribute is not in the schema) is ignored and the renew succeeds.
- [ ] **AC-5 (L-21 amended: enquire only about a live listing)** — `enquire()` at `expiresAt`
      succeeds. At `expiresAt + 1 s` it throws `ListingNotPublished`. Withdrawn and draft listings
      are refused as before. L-22 is still checked after L-21.
- [ ] **AC-6 (an expired listing is still published)** — at `expiresAt + 1 s`:
      - `revise()` succeeds and still checks L-13, because P's status is `Published`. A missing
        required value gives `ListingIncomplete`.
      - Re-filing gives `PublishedListingCannotBeRefiled` (L-15).
      - `withdraw()` succeeds, giving status `Withdrawn` with `expiresAt` unchanged.

### Application / persistence (real DB, DAMA)

- [ ] **AC-7 (renew handler)** — `RenewListingHandler` gets the listing, reads `statusOf()` and
      `schemaOf()` for its category, renews it, and saves it, all **inside `holdSteady()`**. A new
      `CategoryTreeLockTest` case records that the lock is held at the save. The handler dispatches
      nothing (a recording dispatcher stays empty). A malformed id gives `ListingNotFound`.
- [ ] **AC-8 (every publish path sets the row)** — with a frozen clock at `t`:
      - `DraftListing(publish: true)` gives a row with `expires_at = t + 30 d`.
      - `ReviseListing(publish: true)` on a draft gives the same.
      - After a withdraw, `ReviseListing(publish: true)` at `t2` gives `t2 + 30 d`.
- [ ] **AC-9 (column shape)** — `information_schema` shows `listing_listing.expires_at` as
      `timestamp with time zone`, precision 0, nullable. Its default is null (`NULL::timestamp with
      time zone` or none). There is no index on it and no CHECK naming it. After T7, `make
      migration.make` generates nothing.
- [ ] **AC-10 (backfill, a hand-check on the dev DB, recorded in the T7 commit message)** — before
      migrating, the dev DB holds one draft, one published and one withdrawn row. After migrating:
      - The published and the withdrawn rows have the same `expires_at`, within
        `[migration start, migration end] + 30 d`, in whole seconds.
      - The draft's `expires_at` is NULL.
      - Every `published_at` is unchanged.
      - `search_listing_text` is byte-identical, because the trigger is `UPDATE OF title,
        description` and does not fire.
      - Re-running the migration's UPDATE by hand changes 0 rows.
      - The runbook's post-deploy query returns `0`.

### Public page and contact page

- [ ] **AC-11 (hidden the moment it passes)** — anonymous `GET /listings/P` with the clock at
      `expiresAt` gives 200. At `expiresAt + 1 s` it gives **404**, and that 404 is byte-identical,
      after `ReadsListingPages::normalised()`, to the 404 for a withdrawn, an unknown and a
      malformed id. The response is the same 404 when signed in as Ann. After Ann renews, the page
      gives 200 again. The page still uses **3** statements without values and **≤ 5** with values
      (listing-publish AC-24), and `PublicListingTest`'s `seller_id` assertion stays green
      unchanged.
- [ ] **AC-12 (no contact with an expired listing)** — Bob's `GET` and his valid `POST` to
      `/listings/P/contact` at `expiresAt + 1 s` both give 404. No `listing_enquiry` row is
      written, no mail is queued, and no `seller_contact_*` limiter token is consumed.
- [ ] **AC-13 (earlier enquiries live on)** — Bob enquired at `t + 1 d`. At `t + 31 d` Ann can still
      open `/enquiries/{id}` (200), answer it (the mail is sent and `answered_at` is set) and report
      it.

### Search

- [ ] **AC-14 (one fragment)** — the fixture holds listings **L1** and **L2** with the same
      category, title words, values and price, where L2 expires 1 s before the clock. In
      `BrowseListingsTest`, through `BrowseListingsHandler`:
      - L1 is in the hits and L2 is not.
      - The total and every count for a choice, boolean or number bucket (including number
        `min`/`max`) are computed as if L2 did not exist. The test compares them with the same
        fixture **without** L2.
      - The rule holds for a text query (exact and similar match), for a price filter, and when a
        facet is selected (its disjunctive count statement).
      - With the clock at L2's `expiresAt`, L2 is counted.
- [ ] **AC-15 (one instant per request)** — `PostgresSearch` asks the `Clock` **exactly once** per
      `search()` call (a counting clock double). Every recorded statement of that call binds the
      same `now` value (`QueryRecordingStatement::uninstallWithValues()`).
- [ ] **AC-16 (no database clock)** — after stripping comments, the code in
      `Infrastructure/Search/` and in `DbalSellerDrafts.php` contains none of `now()`,
      `CURRENT_TIMESTAMP`, `LOCALTIMESTAMP`, `clock_timestamp`, `statement_timestamp` or
      `transaction_timestamp`, matched case-insensitively. These are new scans in
      `SearchIsolationTest` and `ListingIsolationTest`.
- [ ] **AC-17 (no plan regression)** — `SearchIndexUsageTest` passes with its assertions unchanged
      (only its fixture's clock is rebased, AC-23). The statement count per `/browse` request stays
      ≤ 5 + k. No migration adds an index.

### "Your listings" and renew

- [ ] **AC-18 (the list)** — `GET /sell/drafts` for Ann shows one row per listing:
      - Draft: label *"Draft"*, no Renew button, no View link.
      - Live: *"Published"*, *"Expires on 2 January 2027"* (the date shown is `expiresAt`'s date,
        formatted `j F Y`), a Renew button and a View link.
      - Expired: *"Expired"*, *"Expired on <date>"*, a Renew button and **no** View link.
      - Withdrawn: *"Withdrawn"*, no Renew button.
      Each Renew is `<form method="post" action="/sell/drafts/{id}/renew">` with a CSRF token whose
      id is `renew-listing-<id>`. The page still issues **2** statements for its data, as in
      listing-publish AC-27.
- [ ] **AC-19 (renew works)** — Ann's `POST` with a valid token, with the clock at `t + 40 d`
      (expired), gives 303 to `/sell/drafts` and the flash *"Renewed. It is public until <date>."*.
      In the row, `expires_at = t + 70 d` and `published_at = t`. `/listings/P` then gives 200 and
      `/browse` lists P. A double submit gives the same success (the second renew is at most one
      second later).
- [ ] **AC-20 (renew refusals)** — nothing is written in any case below, and nothing is logged at
      `error` (`RecordingSentryTransport` stays empty):
      - A missing or invalid token gives **403**, checked before the lookup, so it is the same for
        every id.
      - Bob's valid token for Ann's listing (minted through the real token manager), an unknown
        id and a malformed id give one identical 404.
      - A draft or a withdrawn listing gives 303 to the list with the error flash *"Only a
        published listing can be renewed."*.
      - `ListingIncomplete`, `InvalidAttributeValue`, `UnknownCategory` and `CategoryIsNotALeaf`
        each give 303 to the list with the error flash *"This listing needs updating before it can
        be renewed. Edit it, save, then renew."*.
      - `GET /sell/drafts/{id}/renew` gives 405.
      - An anonymous `POST` goes to the firewall entry point, as every `/sell` route does.
- [ ] **AC-21 (Catalog's guards are blind to expiry too)** — `StatusBlindGuardsTest` gains an
      expired-listing case. A category with only an expired listing still refuses delete (C-23)
      and gaining a child (C-24). Its attribute still refuses hard delete (C-25), and its option
      still refuses removal (C-26).

### Cross-cutting

- [ ] **AC-22 (isolation and privacy unchanged)** — `ListingIsolationTest` and `SearchIsolationTest`
      stay green with the AC-16 scans added. `PostgresSearch` still never names `seller_id`. No
      Search Domain or Application file changes, and nothing under `Domain/Search` gains a type.
- [ ] **AC-23 (time bomb defused)** — these fixtures are relative to the real now, in whole seconds
      and UTC:
      - `ListingFactory::published()` without `$at` publishes at a past instant within the last day.
      - The fixed-date `$at`/`t()` helpers in `BrowseListingsTest`, `FullTextSearchTest`,
        `BuildsTheTextFixture`, `ListingPublishHandlersTest` and `SchemaDriftTest` either do the
        same, or freeze the `Clock` that the read under test uses.
      A test asserts that a default `published()` listing is live under `SystemClock` with at least
      29 days left. `grep -rn "published(" tests` shows no fixed calendar date passed to a read
      that uses `SystemClock`.
- [ ] **AC-24 (tests bite)** — each mutation fails a named test, recorded in the commit message:
      - (a) `publish()` does not set `expiresAt`: AC-1 / AC-11
      - (b) the lifetime is 29 or 31 days: AC-1
      - (c) `isLiveAt()` uses `<` (expired at the boundary second): AC-2 / AC-5
      - (d) `findPublished()` uses `expires_at > :now`: AC-11 (boundary)
      - (e) `findPublished()` has no expiry predicate: AC-11 / AC-12
      - (f) the expiry predicate is missing from `matching()`: AC-14
      - (g) the predicate is only in the hits statement, not in `matching()`: AC-14 (counts)
      - (h) `now()` replaces `:now` in either read: AC-11 / AC-14 (the moved clock) and AC-16
      - (i) renew extends from the current `expiresAt`: AC-3
      - (j) renew moves `publishedAt`: AC-3 / AC-19
      - (k) renew accepts a withdrawn listing: AC-4 / AC-20
      - (l) renew skips L-13: AC-4
      - (m) renew skips the stored-value re-check (L-14 shape): AC-4 (stale)
      - (n) `RenewListingHandler` runs outside `holdSteady()`: AC-7
      - (o) `enquire()` checks the status only: AC-5 (`EnquiryHandlersTest`, since the controller's
        `findPublished()` hides it from HTTP tests)
      - (p) an expiry or status filter in `ListingCategoryUsage`: AC-21
      - (q) the renew route checks CSRF after the lookup: AC-20 (same 403 for every id)
      - (r) `PostgresSearch` reads the clock per statement: AC-15
      - (s) `withdraw()` or `revise()` touches `expiresAt`: AC-1 / AC-6
- [ ] **AC-25** — `make check` is green, `make test` passes **twice in a row**, Deptrac reports 0
      violations with `--fail-on-uncovered`, and the CI-mode run (`php -d zend.assertions=-1
      vendor/bin/phpunit`) is green.

---

## Failure contract

| Condition | Expected behaviour | Kind |
|---|---|---|
| A buyer opens an expired listing (bookmark, old link, back button) | The same 404 as withdrawn, draft, unknown or malformed, for everyone including the seller. | by design |
| A buyer is on `/browse` when a listing on the page expires | The next update (the re-request, ADR-0028) leaves it out. The open page is not live. | by design |
| A listing expires between the contact page's GET and its POST | The POST's `findPublished()` gives 404 and nothing is written. If it expires between that read and the handler, `enquire()` throws `ListingNotPublished` and the existing catch gives the same 404. | race |
| The seller answers an enquiry about a listing that has since expired | Allowed (AC-13). The enquiry outlives the listing's visibility, as it outlives a withdrawal (ADR-0030). | by design |
| Renew with a missing or invalid CSRF token | 403 before any lookup. | tampering |
| Renew someone else's, an unknown or a malformed id | One identical 404. | authz |
| Renew a draft or a withdrawn listing | 303 to the list. Flash *"Only a published listing can be renewed."* A withdrawn listing comes back with "Save and publish" on its edit page, which starts a fresh 30 days. | user error |
| Renew a listing that is incomplete or stale against today's schema | 303 to the list. Flash *"This listing needs updating before it can be renewed. Edit it, save, then renew."* Nothing written. Saving the edit form shows the missing or stale fields, because L-13 bites on revise while published. | user error |
| Double-click on Renew | Two renews: the second sets `expiresAt` at most one second later. Harmless, no error. | race |
| Renew races an admin's schema change | Prevented by the shared tree lock (`holdSteady()`): the renew sees the schema before the change or after it, never half of it. | concurrency |
| Deploy window, before the migration has run | Every Doctrine load of a listing, every `DbalSellerDrafts` read and **every `/browse` request** select the missing `expires_at` and give 500, each reported to Sentry, for seconds. Accepted, as for earlier Listing slices. It ends when `migrate` completes. | deploy |
| Rollback to the previous image after the migration has run | The old code publishes rows with `expires_at` NULL. After redeploying the new code, those rows would be invisible. The runbook's post-deploy query catches them, and its idempotent UPDATE fixes them (plan §Data). | deploy |
| A seeded `muzbar_bench` older than 30 days | Every bench listing has expired, so the benchmark measures an empty catalogue. The runbook says to reseed: never reuse a bench DB, drop it afterwards (ADR-0026). | ops |
| Postgres down | The usual 500. | dependency |

---

## Open questions for the owner

Each has a recommended default, and the plan is written to the default.

- **Q1: Is "expired" a predicate or a state?**
  **Recommend: a predicate**, `expires_at >= :now` in every public read. No job can be late, so a
  listing is hidden *at* its expiry second, not at the next cron tick. No new `ListingStatus`, no
  transition, no recurring work in this slice. The cost is that every public reader must carry the
  predicate. There are three today: `findPublished()`, `PostgresSearch::matching()` and
  `Listing::isLiveAt()`, each pinned at the boundary second (AC-2, AC-11, AC-14). The rejected
  alternative, a status that a job writes, is in plan D1.
- **Q2: Renewing an unexpired listing: from now or from the current expiry? Any cap?**
  **Recommend: always from now, with no cap needed.** `expiresAt` can never be more than 30 days
  ahead, so a seller cannot pre-buy a year of visibility for sold gear. Renewing early gives up
  the days left, which is the honest price. Stacking would need a cap, and a cap is a rule to
  maintain.
- **Q3: Does renew re-check the listing against today's schema, as publish does?**
  **Recommend: yes, always** (L-2, the in-force stored values, L-13). Renewing an expired listing
  makes it public again, and ADR-0021's rule is "required bites on writes that are, or make, a
  listing public". Checking on every renew, live or expired, keeps one rule with no branch. It
  also gives a property for free: every visible listing passed the schema at most 30 days ago. The
  cost is that a renew can be refused, and the seller then edits first.
- **Q4: Is an expired listing renewable forever, or only for N days?**
  **Recommend: forever.** A cutoff is a rule with no reader. Deleting long-expired listings is a
  retention decision (ADR-0012's kind), with GDPR erasure. It belongs to a later slice, not here.
- **Q5: Does renew move `published_at`, and with it the newest-first order?**
  **Recommend: no.** Otherwise renew becomes a free daily "bump", which is exactly what a paid
  *featured* tier (Phase 3 Billing) sells. *"Listed on"* stays the date it went public. Known gap,
  not this slice's problem: withdraw-then-publish-again already moves `published_at`
  (ADR-0021 d.8).
- **Q6: Renew available any time on a published listing, with the button always shown?**
  **Recommend: yes.** Renewing from now makes an early renew harmless (Q2), so no window rule is
  needed. Item 12's reminder will simply point at the same action.
- **Q7: Withdrawn listings: no Renew; publish-again gives a fresh 30 days?**
  **Recommend: yes.** One door per transition: renew extends a published listing, and publish moves
  a withdrawn listing back to published, with new `publishedAt` and `expiresAt` values.
  `publish()` on an expired (still published) listing stays a no-op, so renew is the **only** way
  back from expired.
- **Q8: Should the 30 days be a domain constant or an environment variable?**
  **Recommend: a constant** (`Listing::LIFETIME_DAYS = 30`). The PRD fixes it, and it is a rule
  about a listing, like `LIFETIME_SECONDS` on the challenges (ADR-0011/0012). An env var would let
  the box and the tests disagree.
- **Q9: Show the expiry date to buyers?**
  **Recommend: no.** Buyers see *"Listed on"* (ADR-0021). An expiry date invites "is this still
  available?" noise and says nothing about whether the gear is sold.

Also decided in the plan, not by the owner (object if you disagree). **Enquiries about an expired
listing are refused, but answers and reports on earlier enquiries still work** (D6). **An expired
listing is still `Published`**, so its seller can edit it under L-13 and L-15 and can withdraw it
(D5).

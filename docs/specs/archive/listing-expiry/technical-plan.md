# Technical Plan: listing-expiry

> The *how*. Disposable. Written after the feature-spec is drafted, approved with it before any code.
> Follows DDD canonical order. Decisions are numbered **D1…** so ADR-0031 can cite them.

## Decisions

**D1: "Expired" is a predicate on a stored instant, not a status that a job writes** (Q1).

| Option | For | Against |
|---|---|---|
| **A. Predicate** *(chosen)*: store `expires_at`, and every public read filters `expires_at >= :now` | Hidden **at** the second it expires, and no job can be late, skipped or crashed. There is no recurring work, so ADR-0012 d.5 (cron vs Scheduler) is not re-opened here; it stays with item 12. L-12 is untouched: three statuses, three transitions. Renewing an expired listing is just moving one instant. | Every public reader must carry the predicate. There are three today: `Listing::isLiveAt()`, `findPublished()` and `PostgresSearch::matching()`. Each is pinned at the boundary second, and mutations (d)–(h) bite. |
| B. `ListingStatus::Expired`, written by a scheduled job | The status column alone says what is public, and the readers are unchanged. | A late or dead job leaves gear public past its 30 days, silently. That is the failure mode ADR-0012 had to build three signals for. It needs a fourth transition, and `Expired → Published` on renew. A seller's edit racing the job is a lost update on `status`. And it would be the **first** state of a Listing written by something other than its seller, which is a new kind of writer for a slice that needs none. |
| C. Both: a predicate for correctness and a job writing a status for convenience | — | Two definitions that can disagree, with nothing to say which one wins. |

ADR-0021's Consequences predicted that *"Phase 2's expiry adds a status and a transition, not a
redesign"*. It adds neither. That is an ADR-0021 amendment, not a contradiction: the prediction was
a guess, not a decision.

**D2: L-29. `expiresAt` is set by `publish()` (to `publishedAt + 30 d`) and by `renew()` (to
`now + 30 d`), and by nothing else. It is null exactly when `publishedAt` is null.** `withdraw()`
keeps it. The status already hides a withdrawn listing, and publish-again overwrites it. `revise()`
never reads or writes it. There is no CHECK, for the same reason as ADR-0021 d.8: the aggregate is
the only writer, and a hand-written CHECK on a mapped table is a re-diff risk.
`public const int LIFETIME_DAYS = 30` on `Listing` is a domain constant (Q8). The arithmetic is
`$now->add(new \DateInterval(sprintf('P%dD', self::LIFETIME_DAYS)))`. Because `Clock` is UTC, this
is exactly 2 592 000 s, with no DST.

**D3: L-30. "Live" is `status = Published ∧ now ≤ expiresAt`. A listing is live *at* its expiry
second and expired one second later.** This is the I-18 convention (`isExpiredAt(): $at >
$expiresAt`, valid at the boundary). With whole-second timestamps, any other operator shortens
every listing by a second in exactly the case a test checks. The Domain definition is
`Listing::isLiveAt(\DateTimeImmutable $now): bool`. The SQL readers repeat it as
`l.status = 'published' AND l.expires_at >= :now`. A NULL `expires_at` compares as unknown, so it is
**not** live, which fails closed. The runbook's query guards against that state (§Data). Three
copies of one rule is the price of D1. Each copy has a boundary test on **both** sides (AC-2,
AC-11, AC-14), because a test on one side proves nothing about the operator.

**D4: "Now" for SQL comes from the `Clock` port as a bound parameter, never from `now()`.**
- **Testability.** Functional tests move time with `MovableClock` (the `MessengerQueueHealthTest`
  pattern: `set(SystemClock::class, …)` plus `disableReboot()`). The database's clock cannot be
  moved. With `now()`, every "expires at the second" test would have to wait 30 days or write raw
  rows.
- **One instant.** `Clock` is whole seconds, while `now()` has microseconds and is frozen at
  transaction start. Two clocks disagree at the boundary second.
- **Once per request.** `PostgresSearch::search()` calls `$clock->now()` **once** and passes the
  instant to every `matching()` call. Then the total, the hits and every count of one page agree,
  even when a listing expires mid-request (AC-15).
- The value is bound as `$now->format('Y-m-d H:i:sP')` with no SQL cast. The `timestamptz` column
  types it, the same way pdo_pgsql leaves typing to the column for the integer bounds.
- A scan (AC-16) refuses the database's clock functions in `Infrastructure/Search/` and in
  `DbalSellerDrafts.php`.

The migration's backfill is the one deliberate exception (D10). It runs once, at deploy time, and
deploy time is exactly what it means.

`Clock` is `Domain\Shared`, the shared kernel, so injecting it into `PostgresSearch` adds no
cross-context dependency, and `SearchIsolationTest` already admits `Shared`. It is **not** added to
`FacetedQuery`. "Now" is not something the buyer chose. It is a fact of the read, like the snapshot
it reads, and putting it in the query VO would make every Search Domain test pass a time it does
not care about.

**D5: An expired listing is still `Published`, for every write rule.** L-11 and L-13 key on
**status**, not on visibility. So `revise()` while expired checks L-13 and L-15, `withdraw()` works,
and `publish()` is a no-op. This needs no code: it falls out of D1. Coherence check: the seller must
satisfy L-13 to renew anyway (D7), so checking it on an expired listing's edit only surfaces the
same fields one step earlier, in the form that can fix them.

**D6: L-21 narrows from "published" to "live". Answers and reports are unchanged.**
`Listing::enquire()` already receives `$now`. It becomes `if (!$this->isLiveAt($now)) throw
ListingNotPublished::cannotEnquire(…)`, with the same exception and the same 404 at the controller.
An enquiry made while the listing was live can still be answered and reported after expiry.
`Enquiry` never consults its listing's status (ADR-0030: an enquiry outlives a withdrawal). Expiry
is the same case.

**D7: L-31. `renew(SellerId $by, CategoryStatus $status, AttributeSchema $schema, \DateTimeImmutable
$now)` follows publish's gate.** The order is:

1. L-6, the seller.
2. Status: `Published`, live or expired. Otherwise `ListingNotPublished::cannotRenew()`.
3. L-2 on the current category.
4. L-9 on the in-force stored values (the L-14 shape; dormant values are skipped).
5. L-13.
6. Assign `expiresAt = now + 30 d`.

Every check runs before the assignment. `publishedAt` is untouched (Q5). No event is recorded (D8).
It is never a no-op: time moves.

`publish()` and `renew()` share one private `assertPublishable(CategoryStatus, AttributeSchema)`
holding steps 3–5. That is an extract of what `publish()` already does, so the two doors cannot
drift. Why renew re-checks at all (Q3): renewing an expired listing **makes it public**, and ADR-0021
d.2/d.3 say that write checks. Renewing a live one keeps it public for another 30 days. One rule
for both is simpler than a branch on "was it expired?", and the 30-day staleness bound in the spec
falls out of it.

Renew runs `from now` (Q2), so there is no cap and no stacking. A double submit is two harmless
renews.

**D8: No domain event.** `ListingPublished` stays the only Listing event. Its payload and its
recording on every real publish (including publish-again) are unchanged. `renew()` records nothing,
because nothing listens. Item 12 needs no event: it reads `expires_at` (D12). Item 14 decides
whether a renewal of an expired listing re-fires alerts. If it does, it adds `ListingRenewed` then:
one `recordThat` in `renew()`, plus the release-inside, dispatch-after shape already in
`RenewListingHandler` (D11). Adding it now would ship a payload shaped before its consumer
(ADR-0021 d.5's caution, without d.5's reason: there, `ListingPublished` was the roadmap's named
trigger).

**D9: No index, and no promoted column.** The predicate filters rows the plans already fetch
through `listing_listing` (the subtree join, or a scan). ADR-0026 measured the service time as
dominated by planning and the facet `EXISTS` legs, not by `listing_listing` row filtering. Proof:
- `SearchIndexUsageTest` passes unchanged (AC-17). It proves usability, not choice.
- The phase gate (item 15) re-runs the 10 req/s benchmark on this query.

Known ceiling: expired rows stay `published` forever (Q4), so the table grows with **history**, not
with live inventory. The seeder makes only live listings, so the benchmark does not see this.
`ponytail:` comment at the predicate: *add a partial index `(expires_at) WHERE status =
'published'`, or retention for long-expired rows, when `EXPLAIN` on real volume shows expired rows
dominating the scan.* Item 15's plan should seed some expired rows. This is noted in the roadmap,
not done here.

**D10: The backfill is `migration time + 30 d`, idempotent, and covers withdrawn rows too.**
```sql
ALTER TABLE listing_listing ADD expires_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL;  -- generated
UPDATE listing_listing
   SET expires_at = date_trunc('second', now()) + interval '30 days'
 WHERE published_at IS NOT NULL AND expires_at IS NULL;                                 -- hand-added
```
- `published_at + 30` would hide every listing published more than 30 days ago on deploy (the
  roadmap's warning).
- Withdrawn rows are included to keep L-29 ("null exactly when never published") true in the data,
  not only in new rows. The value is harmless: the status hides them, and publish-again overwrites
  it.
- The `WHERE expires_at IS NULL` makes the statement safe to re-run by hand after a rollback (§Data).
- The UPDATE does not fire `trg_search_listing_text`, which is `UPDATE OF title, description`. That
  is checked in AC-10, not assumed.
- `now()` here is deploy time, which is what the backfill means (the D4 exception).

**D11: `RenewListingHandler` has the publish shape and runs inside `holdSteady()`.** It does
`get → statusOf(categoryId) → schemaOf(categoryId) → renew(…, $clock->now()) → save`, all inside the
closure, following ADR-0019 d.5 (every write of a `Listing`). The shared lock is also what makes
`schemaOf()` true until commit, and L-13 needs that. The closure returns nothing to dispatch (D8).
The call site gets a one-line comment naming the event shape item 14 would add.

**D12: Item 12 stays easy. Nothing here precludes it.** The reminder's query is
`status = 'published' AND expires_at BETWEEN :now AND :now + 3 d`. Its "idempotent per listing per
period" can key on the **`expires_at` value itself**: a renew moves it, so a new period gets a new
reminder, with no "reminded" flag needed. Item 12 owns that column or table if it wants one, and
any index. The renewal link's page (item 12) POSTs to a token-authenticated twin of this slice's
renew action, or to this one after sign-in. Either way it calls the same `RenewListing` command.
This slice adds no GET that changes state (ADR-0015).

**D13: "Your listings" computes "expired" in its own SQL, with the same bound `:now`.**
`forSeller()` selects `expires_at` and `(status = 'published' AND expires_at < :now) AS expired`.
That is the complement of D3's live predicate, written once in the class that holds the other
copy. It does not compare in PHP or in Twig, which would be a fourth definition. The statement
count is unchanged.

## Domain layer (pure PHP) — `App\Domain\Listing`

- **Aggregate `Entity/Listing`:**
  - New property `private ?\DateTimeImmutable $expiresAt`, a constructor argument. `draft()` passes
    `null`.
  - `public const int LIFETIME_DAYS = 30;`
  - `publish()` adds `$this->expiresAt = self::expiryFrom($now);` beside `publishedAt`. The no-op
    branch is unchanged, so publishing an already-published listing, live or expired, does not
    renew it (Q7).
  - New `renew(SellerId $by, CategoryStatus $status, AttributeSchema $schema, \DateTimeImmutable $now):
    void`, per D7.
  - New `isLiveAt(\DateTimeImmutable $now): bool`, per D3.
  - `enquire()` uses `isLiveAt($now)` (D6).
  - Reader `expiresAt(): ?\DateTimeImmutable`.
  - Private `assertPublishable()`, extracted from `publish()` (L-2, L-9 on in-force values, L-13),
    and private static `expiryFrom(\DateTimeImmutable): \DateTimeImmutable`.
  - The docblock gains a THE EXPIRY CONTRACT paragraph covering L-29…L-31: a predicate, not a status;
    "an expired listing is still published"; never a sweep; the `Clock` instant goes into SQL as a
    parameter.
- **Invariants.** The Listing series continues after L-28.
  - **L-29**: `expiresAt` is set to `publishedAt + LIFETIME_DAYS` by every real `publish()` and to
    `now + LIFETIME_DAYS` by every `renew()`. Nothing else writes it. It is null exactly when
    `publishedAt` is null.
  - **L-30**: a listing is **live** at `$now` iff it is `Published` and `$now ≤ expiresAt`. Only
    live listings are public: the public page, contact, search and enquiries. Readers repeat the
    predicate in SQL with the `Clock` instant bound (D3, D4).
  - **L-31**: only the seller renews (L-6 first). Only a `Published` listing, live or expired, can
    be renewed. Renew re-checks L-2, the in-force stored values and L-13 exactly as `publish()`
    does, then sets `expiresAt = now + LIFETIME_DAYS`. `publishedAt` is never moved by renew.
  - **L-21 (amended)**: an enquiry is sent only about a **live** listing.
- **Value objects:** none new. A `Lifetime` VO for one constant would be ceremony.
  `ListingStatus` is **unchanged** (D1).
- **Exceptions:** `ListingNotPublished::cannotRenew(ListingId)` is a new named constructor. There is
  no new class.
- **Domain events:** none (D8).
- **Ports:** none new. `ListingRepository`, `Categories` and `Clock` are reused.

## Application layer — `App\Application\Listing`

- **Command** `Command/RenewListing`: `final readonly`, `string $listingId`, `string $sellerId`
  (the `WithdrawListing` shape).
- **Handler** `Handler/RenewListingHandler(ListingRepository, Categories, Clock)`: D11's flow.
  A malformed id gives `ListingNotFound::withMalformedId()`, the same as withdraw. The `@throws`
  list is `ListingNotFound`, `InvalidSellerId`, `NotTheSeller`, `ListingNotPublished`,
  `UnknownCategory`, `CategoryIsNotALeaf`, `InvalidAttributeValue` and `ListingIncomplete`.
- **No change** to `DraftListingHandler` or `ReviseListingHandler`: `publish()` sets `expiresAt`
  itself. `SendEnquiryHandler` already passes `$clock->now()` to `enquire()`. Its docblock gains
  "a listing that expires racing this request is the same harmless case as a withdrawal".
- **Idempotency:** a renew is never a no-op, but repeating it is harmless (D7). There is no
  handler branch.

## Infrastructure layer

- **Persistence:**
  - `Listing.orm.xml` gets `<field name="expiresAt" column="expires_at" type="datetimetz_immutable"
    nullable="true"/>`, with a comment pointing at L-29 and saying there is no CHECK and no index
    (D9).
  - The migration is generated by `make migration.make`, then the D10 UPDATE is appended by hand,
    with a header comment covering D10's four points.
  - `DbalSellerDrafts` gets `Clock` injected and changes in three places:
    - `findPublished()` adds `AND l.expires_at >= :now` to its WHERE.
    - `forSeller()` selects `expires_at` and D13's `expired` flag.
    - `find()` selects `expires_at`, for the edit page (unused by it today, but `DraftRow` is shared).
    `DraftRow` gains `expiresAt: ?string` and `expired: bool`. The class docblock is extended: "live,
    not merely published", and "`:now` is the `Clock`'s, never `now()`".
- **Search:**
  - `PostgresSearch` gets `Clock` injected. `search()` reads it **once** and passes the instant to
    `total()`, the hits statement and `facets()` → `count()` → `matching()`.
  - `matching()` gets one more fixed clause: `$where = "l.status = 'published' AND l.expires_at >=
    :now"`. It is never subject to `$omit`, like the price and text predicates.
  - `facetSchemaFor()` reads no listing rows and is unchanged.
  - The class docblock's "one fragment" list gains **S-19, "live only"**, continuing the S-series.
- **HTTP / UI:**
  - `SellController::renew()`: `#[Route('/drafts/{id}/renew', name: 'app_sell_draft_renew', methods:
    ['POST'])]`. It copies `withdraw()` exactly:
    1. Check CSRF `renew-listing-<id>` **before** the lookup, giving 403.
    2. `find($id, $user->id())`, or 404.
    3. Call the handler.
    4. Map the exceptions to the flashes in the failure contract.
    5. Redirect 303 to `app_sell_drafts`.
    The success flash interpolates the new expiry as `j F Y`. The handler returns `void` (as
    `WithdrawListingHandler` does), and the controller re-reads the row with `find()` after
    success. That is one more query on the POST, not on the list page.
  - `listing/drafts.html.twig`:
    - The status label uses `draft.expired ? 'Expired' : draft.status|capitalize`.
    - It shows *"Expires on …"* or *"Expired on …"* (`|date('j F Y', 'UTC')`) for published rows.
    - It shows the Renew form for `draft.status == 'published'`.
    - It shows the View link only when the row is published and not expired.
    - Class names `draft-expired` and `draft-renew` keep the styling additive. There is no new
      SCSS beyond what `.draft` already gets.
  - `ListingController` and `EnquiryController`: **no change**. Both go through `findPublished()`.
    Their docblocks' "one 404" lists gain "expired".
- **Async / schedule:** none (D1, and D12 for item 12).
- **External:** none.
- **DI wiring:** none beyond autowiring. `Clock` is already aliased to `SystemClock` in
  `services.yaml`, and `DbalSellerDrafts` and `PostgresSearch` are autowired.

## Interface boundary & input contract

| Surface | Accepts | Refuses |
|---|---|---|
| `POST /sell/drafts/{id}/renew` (signed in) | `_token` valid for `renew-listing-<id>`; `{id}` = a listing of the session's seller | bad/missing token → 403 (before lookup); other seller / unknown / malformed id → one 404; draft / withdrawn → 303 + error flash; schema refusals → 303 + error flash; GET → 405 |
| `RenewListing` | `listingId` string, `sellerId` string | malformed listing id → `ListingNotFound`; malformed seller id → `InvalidSellerId` |
| `Listing::renew()` | `SellerId`, `CategoryStatus` + `AttributeSchema` of the listing's **own** category read under `holdSteady()`, a whole-second UTC `now` | per D7 |
| `GET /listings/{id}`, `/listings/{id}/contact` | unchanged | expired joins the one 404 |
| `GET /browse` | unchanged | expired listings simply do not match |

The seller id comes from the session only. No request parameter carries a time, and no route takes
a date.

## Data & migrations

- **`listing_listing.expires_at timestamptz(0) NULL`**: no default, no index (D9), no CHECK (D2).
  Backfill per D10, in the same migration.
- **Deploy window:** this slice widens the existing one in `docs/infrastructure.md` §*Listing: the
  deploy window*. Until `migrate`, the following give 500 for seconds: every Doctrine load of a
  `Listing`, every `DbalSellerDrafts` read ("Your listings", the edit page, the public page,
  contact), and **`/browse`**, which is new this time. Accepted, as before.
- **Runbook** (T17): a new `docs/infrastructure.md` section, *Listing: `expires_at` backfill
  (`listing-expiry`)*:
  1. **Pre-deploy:** nothing to stop for. Optionally record `SELECT count(*) FROM listing_listing
     WHERE status = 'published'` as the baseline.
  2. **Post-deploy check:** `SELECT count(*) FROM listing_listing WHERE published_at IS NOT NULL AND
     expires_at IS NULL` must be **0**, and `SELECT count(*) FROM listing_listing WHERE status =
     'published' AND expires_at >= now()` must equal the baseline. Using `now()` is fine here: a
     human is asking the database.
  3. **After a rollback, then a redeploy:** the old image may have published rows with NULL
     `expires_at`, which are invisible under the new code. Re-run D10's UPDATE by hand. It is
     idempotent.
  4. **Bench:** a `muzbar_bench` seeded more than 30 days ago holds only expired listings. Reseed
     it. This is one line under §*Search: latency benchmark*.
  5. A result-log table: date, baseline, post-check, action.
- **Erasure:** no new table and no new personal data.

## Test plan

- **Domain unit** (`ListingTest`, extended; `ListingRenewTest` if it reads better as its own file):
  - AC-1…AC-6, using `FrozenClock` instants.
  - Every refusal asserts `expiresAt`, `status`, `publishedAt` and an empty `releaseEvents()`.
  - Each boundary is tested on **both** sides.
- **Application / Integration:**
  - `ListingRenewHandlerTest`: AC-7 and AC-8.
  - `CategoryTreeLockTest`: a renew case (mutation (n)).
  - `EnquiryHandlersTest`: an expired case (mutation (o)).
  - `StatusBlindGuardsTest`: an expired case (AC-21).
  - `ListingSchemaTest` or `ListingAttributeValuesSchemaTest`'s neighbour: the AC-9 shape.
- **Functional:**
  - `PublicListingTest`: AC-11, with `MovableClock`.
  - `SellerContactTest` / `EnquiryAnswerTest`: AC-12 and AC-13.
  - `SellRenewTest`, which is new: AC-18…AC-20, with `ClearsRateLimiters` where needed. Bob's
    token is minted through the real token manager, as in listing-publish.
- **Search:**
  - `BrowseListingsTest`: AC-14 (the L1/L2 twin fixture, compared against itself without L2).
  - AC-15 uses a counting `Clock` double set on the container before the handler is fetched.
  - The AC-16 scans go into `SearchIsolationTest` and `ListingIsolationTest`.
  - `SearchIndexUsageTest` must pass unchanged (AC-17).
- **Fixture rebasing (AC-23, plan Risk 1):**
  - `ListingFactory::PUBLISHED_AT` is replaced by a relative default ("now − 1 h", truncated to
    whole seconds, UTC).
  - The fixed-date helpers listed in AC-23 move to a relative anchor (yesterday, same clock
    times), or the test freezes the clock its read uses.
  - Tests asserting a rendered *"Listed on 20 November 2026"* derive the expected string from the
    same instant.
- **Performance:** no new benchmark. AC-17, plus item 15's re-run (D9).

## Risks / open questions

1. **The fixture time bomb (the biggest risk in the slice).** `ListingFactory::published()` defaults
   to `2026-11-20 10:00:00`. `BrowseListingsTest`, `FullTextSearchTest` and `BuildsTheTextFixture`
   publish at fixed November times, and `ListingPublishHandlersTest`/`SchemaDriftTest` at
   `2026-11-20` through a `FrozenClock`. As soon as the reads filter on a `SystemClock` "now",
   every such listing published before 2026-11-02 is already invisible, and the rest go dark by
   2026-12-20. Mitigation: T13 lands **before** the read predicates (T9/T10) are switched on, so
   the suite stays green commit by commit, and AC-23 pins it.
2. **Three copies of "live" (D3).** This is accepted, and each copy is pinned at both boundary
   seconds. A **fourth** public reader (a sitemap, an RSS feed, Phase 3's API, item 14's
   "matches") must add the predicate. That is a CLAUDE.md footgun line (T18). Item 14 is meant to
   reuse `SearchPort` and so inherits it.
3. **Expired rows accumulate (D9).** Fine at launch volume. The `ponytail:` comment marks the
   upgrade path, and item 15 should seed expired rows. Not designed here.
4. **`SearchIndexUsageTest` flipping.** A new filter can change the planner's choice on the small
   fixture. The test pins statistics and proves usability with seq scans off, so it should hold.
   If it flips, fix the fixture statistics, not the query (CLAUDE.md's `ANALYZE` lesson).
5. **The deploy window now includes `/browse`.** It is seconds long and accepted. Note it in the
   runbook. Nothing links to `/browse` publicly yet (`/` is still the coming-soon stub).
6. **ADR-0031 is warranted** (T0): *"Listing expiry is a predicate on a stored instant, not a state;
   the instant comes from `Clock` as a bound parameter; renew re-checks like publish."* It takes
   dated amendments to:
   - **ADR-0021**: the Consequences' "adds a status" prediction is reversed; d.9's guards are blind
     to expiry too; d.10's single 404 now includes expired listings.
   - **ADR-0023**: the fragment gains S-19; the fence gains the no-database-clock scan.
   - **ADR-0030**: L-21 now means "live".
   ADR-0012 is cross-referenced, not amended: no recurring work exists, and d.5 stays open for
   item 12.

# Technical Plan: search-alert-subscribe

> The *how*. Disposable. Written after the feature-spec is drafted, approved with it before any code.
> Follows DDD canonical order. Decisions are numbered **D1…** so ADR-0033 can cite them.
>
> **Revised 2026-12-03 after the owner's review:** the unsubscribe token is **deferred to slice 14**
> (its design is in the task list's *Deferred* section), and `/alerts` shows a **derived "Paused"
> marker** (D4, D9).

## Decisions

**D1 — A new bounded context, `Notification`, with one aggregate, `SearchAlert`.** Constitution §4
already assigns *"saved searches + their alert mail"* to `Notification` with `SearchAlert` as its key
aggregate, so this is not a new decision about the map — it is the first code in that box.
Alternatives weighed and rejected:
- **In `Search`.** Search has no aggregate *by design* (ADR-0023: it writes nothing — no consistency
  boundary, a read-only projection). An alert is a member's write with rules (N-4, N-5, N-7).
- **In `Identity`** (a member's preference). It would make Identity depend on Search's vocabulary, and
  the alert's lifecycle (matched, mailed, unsubscribed) has nothing to do with accounts.
- **In `Listing`** (the renewal reminder lives there — ADR-0032). That was right for a reminder *about
  a listing*; an alert is about a *search*, made by someone who has no listing at all.
Notification's Domain imports only `App\Domain\Shared`. Its isolation is proven by a new
`NotificationIsolationTest` (AC-25), copied from `CatalogIsolationTest` — Deptrac enforces layers,
not contexts.

**D2 — `AlertCriteria` is the browse URL's surviving parameters, typed and canonical.** ADR-0028
made the URL the complete state of a search; `BrowseController` already rebuilds *the surviving
query* (`category`, `f`, `r`, `price`, `q`) from the resolved `FacetedQuery`, and the alert slot
receives exactly that array (`search`). So the honest shape of "a search a member can subscribe to" is
that array, and `AlertCriteria` is its Notification-side value object:

```
category: ?uuid
f:        { <attribute uuid>: [ <option uuid> | "yes" | "no", … ] }   sorted keys, sorted unique values
r:        { <attribute uuid>: { min?: "<int>", max?: "<int>" } }     sorted keys, min ≤ max
price:    ?{ currency: "<AAA>", min?: "<whole units>", max?: "…" }   min ≤ max
q:        ?string                                                     1–100 chars, no \p{Cc}, UTF-8
```

- **Stored as exactly `toQuery()`** in a `jsonb` column, every scalar a string, so **one parser,
  `AlertCriteria::fromQuery()`**, serves the POST and the hydration (the DBAL type calls it).
- **Its ids are validated strings, not id VOs.** They are references *inside a value*, never passed
  around, compared across types or hydrated alone; three more `UuidIdShape` classes (+ exceptions,
  + ring entries) would be ceremony. One private UUID regex, the `UuidIdShape` format, after
  `strtolower`. `ponytail:` promote to VOs if Notification ever handles an attribute id outside the
  criteria.
- **No page** (an alert has no page), **no kind** (Notification does not know which attribute is a
  choice; Search does — D4 catches a wrong one).
- **Canonical** — ids lower-cased, `f`/`r` keys sorted, values sorted and de-duplicated, blank
  bounds absent — so **`key()` = `hash('sha256', json_encode(toQuery()))`** identifies "the same
  search" (`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR`). A dedupe key, not
  a secret; the `label_key` precedent (ADR-0017).
- **Bounds mirror Search's** (`MAX_ATTRIBUTES = 20`, `MAX_VALUES = 50`, `MAX_TEXT_LENGTH = 100`),
  pinned by `AlertCriteriaMirrorTest` (AC-3) like `CurrencyMirrorTest`: a drift would make an honest
  alert born paused.
- **What Notification does not check:** that the currency is on Search's allow-list, that the
  category exists, that an option belongs to its attribute, that a value's kind fits. Those are
  Search's facts; checking them here would be a second definition. A forged criterion that fails them
  makes the forger's own alert paused (D4).

**D3 — Search drops, Notification refuses.** `FilterRequest::parse()` never throws: a hostile URL is
a 200 with fewer filters (S-5), which costs one page view a slightly broader result.
`AlertCriteria::fromQuery()` **throws `InvalidAlertCriteria`** on anything malformed (AC-2), because a
dropped criterion in an alert broadens **every future mail** — the alert-spam failure mode. Honest
input is the surviving query, which never trips it. Both call sites carry a comment naming the other.

**D4 — Dormant, not pruned (owner, 2026-12-03) — N-8, L-17 in a second context — with one
definition, used by `/alerts` now and slice 14 later.** An alert's criteria are written once and
**never rewritten**. Whether it is in force is asked of Search and decided by the alert's own value
object:
- **Port `Domain/Notification/Port/SearchCriteria`** (Notification's words): `keptOf(AlertCriteria
  $criteria): array` — *what Search keeps of these criteria against today's schema*, in `toQuery()`
  shape. Adapter **`Infrastructure/Search/Integration/SearchCriteriaForNotification`** — with the
  policy's owner (ADR-0019 d.4; Search's first `Integration` adapter): `FilterRequest::parse()` on
  `toQuery()` → `SearchPort::facetSchemaFor()` → `FacetedQuery::resolve()` → **`BrowseParameters::
  survivingOf()`** (D8 — the very function the browse page's links use). An unknown category
  (`facetSchemaFor()` → `null`) → `[]`. **One addition to the surviving query:** for each `f`
  attribute that is still a facet in the schema but whose every value was dropped, the key with `[]`
  — so "the option went" and "the filter went" stay distinguishable without a second schema read.
  Reads only (ADR-0023), no lock.
- **`AlertCriteria::droppedFrom(array $kept): list<array{kind: 'category'|'attribute'|'option'|
  'price'|'text', id: ?string}>`** — a pure comparison, order- and case-insensitive (it canonicalises
  `$kept` with the same private normaliser, without `fromQuery()`'s refusals: `$kept` may be empty).
  A dropped category is reported alone. **Dormant ⇔ `[] !== droppedFrom(keptOf(criteria))`.** This
  is the **only** definition: `/alerts` uses it for the Paused marker (D9); slice 14 uses it to match
  a dormant alert to nothing. It is in the Domain because it is the part that can be wrong (ADR-0012
  d.2); *what Search keeps* stays Search's.
- **Never stored** (C-22's argument): no column, no flag, no cache, no job. Restoring an archived
  option, or undoing a move, un-pauses an alert with no code. AC-23 scans that Notification never
  reads `archived_at` or a `catalog_` table itself (mutation (v)).
- **Rejected — prune** (delete alerts on archive/delete/move): Catalog's handlers would have to write
  Notification's table or call its port — a new accretion point beside `AttributeUsage`, for a lossy
  outcome (an undo cannot bring the alert back).
- **Rejected — drop the criterion silently** (what Search does on a read): the alert broadens.
- **Rejected — a Catalog guard** ("cannot archive an option an alert names", C-25's shape): an alert
  is a wish, not data; a paused alert tells its member instead.
- **Rejected — a Notification-side check** (`archived_at IS NULL` joins from `/alerts`): a second
  definition that misses every cause it did not list (a move out of the lineage archives nothing —
  AC-22's move case is there to catch exactly that).
- Hard delete of an unused option (C-26 counts listings only) leaves an alert paused **for good**,
  with the fallback wording. Accepted; the member can cancel it.

**D5 — Signed in only, subscribed from the slot by a POST; the overlay's target is the search
itself.** The slot is a form for a signed-in member and an overlay trigger for anyone else, whose
`_target_path` is the page's own browse URL (`path('app_browse', search)`) — so after sign-in the
member is back on the same 0-result search and presses the button. **No GET subscribes** (ADR-0015's
accepted risk: any site can choose where a victim lands after sign-in). No new target-path writer;
`IntendedActionPath` already accepts a `/browse?…` path (≤ 2048 bytes). The form is
`form.search-alert-subscribe`, not `form.search-facets`, so the `search` Stimulus controller's
`submit` handler ignores it, and its `follow` handler ignores the `/login` link (it follows only
`/browse`). The slot renders only when `search` (minus `page`) is non-empty — N-3 at the door.

**D6 — Cancel is a delete (Q3), by the subscriber only.** ADR-0012: *an aggregate governs its state
transitions, not its own non-existence*. A cancelled alert is read by nothing, so the row goes — no
"active" predicate for slice 14 and the cap to remember (four copies of "live" taught that lesson,
ADR-0031). `CancelSearchAlertHandler`: load → **`$alert->assertCancellableBy($subscriber)`** (N-7,
`NotTheSubscriber`; the `assertRedeemableWith()` precedent) → `remove($id)`. The rule that can be wrong
is *who*, so it is the aggregate's. Slice 14 adds a second door (the unsubscribe link) to the same
`remove()`.

**D7 — N-4 and N-5 are decided by the aggregate on facts; the index backstops N-4; nothing locks.**
`SubscribeToSearchHandler` reads `countFor($subscriber)` and `existsFor($subscriber, $key)` and hands
them to `SearchAlert::subscribe(…, int $held, bool $sameHeld, …)`, which checks **N-4 before N-5**
(re-subscribing a held search at the cap is "you already have it", not "too many"). ADR-0016's rule,
scaled down; the only race is a member against themselves:
- **N-4** has an index — `UNIQUE (subscriber_id, criteria_key)` — and `save()` is
  `INSERT … ON CONFLICT (subscriber_id, criteria_key) DO NOTHING`; zero rows → `SearchAlertAlreadyExists`.
  DBAL, not an EM flush: a unique violation in `flush()` closes the EntityManager (CLAUDE.md footgun),
  and `ON CONFLICT` raises nothing. The alert is immutable (N-6), so the EM never needs to track it.
- **N-5** has no index and **no lock**: two concurrent new searches at 19 may make 21. `ponytail:`
  *a per-subscriber `pg_advisory_xact_lock` around count + insert if a cap overshoot ever matters.*

**D8 — One shape parser and one surviving-query builder: `Infrastructure/Search/Http/BrowseParameters`.**
- `fromArray(array $raw): self` — `BrowseController`'s four private statics (`category()`,
  `filters()`, `ranges()`, `price()`) move here unchanged (never `InputBag::all('f')` — the 400
  footgun); readonly `category`, `filters`, `ranges`, `price`, `text`, `page`. Used by
  `BrowseController` and `SearchAlertController`.
- `survivingOf(FacetedQuery $query): array` — the block in `BrowseController` that rebuilds `f`, `r`,
  `price` (whole units) and `q` from the resolved query moves here unchanged. Used by
  `BrowseController` (every link, `data-search-url`) and by `SearchCriteriaForNotification` (D4). So
  "the search the member saw" and "what Search keeps of an alert" are built by the same lines
  (AC-26, mutation (w)).
- It stays in Search's Infrastructure: the browse URL's format is Search's. Notification's controller
  using it is Infrastructure → Infrastructure (Deptrac-legal), recorded in the ADR-0023 amendment.

**D9 — `/alerts`: one hydration, one Search resolution per alert, labels once (an honest budget).**
`ListSearchAlertsHandler` loads the member's alerts with **one** statement (`ownedBy()`, ≤ 20 rows)
and, per alert, calls `SearchCriteria::keptOf()` and `droppedFrom()`. `keptOf()` costs what
`facetSchemaFor()` costs: **≤ 2 statements for an alert with a category** (facets of the lineage; the
named option ids), **0 without one** (`FacetSchema::none()`). Labels for the whole page are read
**once** after that: category names (`DbalCategoryOutline::rows()`), attribute labels and units (new
`DbalAttributeSchema::attributeLabels(list<string> $ids)` — archived included, unknown ids absent)
and option labels (`DbalAttributeSchema::optionLabels()`, which already labels any stored id). Budget:
**1 + 2N + 3**, N ≤ `MAX_ALERTS` = 20 → **≤ 44**, the user refresh excluded (AC-19). `ponytail:`
*per-alert resolution is bounded by the N-5 cap; batch `facetSchemaFor()` by distinct category if
`/alerts` ever shows in the slow log.* Resolving per alert is what makes it the **same** path slice 14
uses — a batched second implementation would be a second definition. A label with no row renders
*"a filter that no longer exists"*. This is a UI crossing into Catalog's read model (ADR-0019's fifth
crossing class).

**D10 — No domain event.** Nothing reacts to an alert being created or cancelled: slice 14 listens to
`ListingPublished`, and a confirmation mail is a non-goal (Q7). A `SearchAlertCreated` with no
consumer is YAGNI (ADR-0030 D5). `SearchAlert` does not use `RecordsEvents`.

**D11 — The subscriber is an id; the address is never copied.** FR-6's *"alongside a user's verified
email"* is met by storing `SubscriberId` (signed in ⇒ verified, `VerifiedAccountUserChecker`) and
letting slice 14's delivery adapter, in `Infrastructure/Identity/Integration/` (ADR-0030's "a port
names a need, not data"), read the address at send time. `notification_search_alert` goes on the
erasure list (ADR-0009 amendment).

**D12 — One limiter, keyed by user id, after validation (Q2).** `search_alert_subscribe`:
`sliding_window`, 10 per 1 hour, default `cache.rate_limiter` pool (so `ClearsRateLimiters` clears
it), **not** raised in the test env (AC-17 exhausts it). Controller order: **CSRF → shapes →
`AlertCriteria::fromQuery()` → limiter → handler** (ADR-0030 D7's order, mutation (j)). A duplicate
costs a token (accepted). No limiter on cancel (bounded by the member's own alerts) or on `GET
/alerts` (≤ 44 statements, signed-in only).

**D13 — Routes.** `GET /alerts` (`app_alerts`), `POST /alerts` (`app_alert_subscribe`),
`POST /alerts/{id}/cancel` (`app_alert_cancel`): `#[IsGranted('ROLE_USER')]` **and** an anchored
`{ path: ^/alerts(/|$), roles: ROLE_USER }` (ADR-0015's belt and braces). **No route
`requirements`** (a route 404 would differ from the controller's). The subscriber id comes from
`SecurityUser::id()` only.

**D14 — The unsubscribe token is deferred to slice 14 (owner, 2026-12-03).** Recorded in ADR-0033 in
one line; the recommended design, with its reasoning, is in the task list's *Deferred* section.

## Domain layer (pure PHP) — `App\Domain\Notification`

- **Aggregate `Entity/SearchAlert`** (`final class`, no `RecordsEvents`):
  - `static subscribe(SearchAlertId $id, SubscriberId $subscriber, AlertCriteria $criteria, int $held,
    bool $sameHeld, \DateTimeImmutable $now): self` — **N-4** (`SearchAlertAlreadyExists`), then
    **N-5** (`TooManySearchAlerts`, `MAX_ALERTS = 20`), then construct; sets `criteriaKey =
    $criteria->key()` with the criteria.
  - `assertCancellableBy(SubscriberId $by): void` — **N-7** (`NotTheSubscriber`).
  - Readers: `id()`, `subscriberId()`, `criteria()`, `criteriaKey()`, `createdAt()`.
  - No mutator (N-6). Docblock: N-1…N-8, D4's dormancy rule.
- **Invariants (Notification series, new):**
  - **N-1** — an alert belongs to exactly one subscriber, fixed at birth.
  - **N-2** — its criteria are well-formed and canonical; malformed input is **refused, never dropped**
    (D3). Kept by `AlertCriteria`.
  - **N-3** — its criteria are not empty. Kept by `AlertCriteria::fromQuery()`; the slot hides itself
    for empty criteria (D5).
  - **N-4** — a subscriber holds at most one alert per criteria (by `key()`); a repeat is "already
    subscribed". Aggregate on a fact; unique index backstop (D7).
  - **N-5** — a subscriber holds at most `MAX_ALERTS = 20` alerts. Aggregate on a fact; no lock (D7).
  - **N-6** — an alert is immutable: no edit; cancel and subscribe again.
  - **N-7** — only its subscriber may cancel (delete) an alert (D6). (Slice 14 adds the unsubscribe
    link as a second door.)
  - **N-8** — an alert's criteria are never rewritten; an alert from which Search drops any criterion
    is **dormant** — shown Paused now, matching nothing in slice 14, never broader (D4). Derived, never
    stored; `AlertCriteria::droppedFrom()` is its one definition.
- **Value objects** (`final readonly`):
  - `ValueObject/AlertCriteria` — D2/D3/D4: `fromQuery(?string $category, array $f, array $r, array
    $price, ?string $q): self`, `toQuery(): array`, `key(): string`, `equals(self): bool`,
    `droppedFrom(array $kept): array`, constants `MAX_ATTRIBUTES`, `MAX_VALUES`, `MAX_TEXT_LENGTH`.
    Text: `0 !== preg_match('/\p{Cc}/u', …)` (invalid UTF-8's `false` refuses), `mb_strlen`, no
    `trim()` — leading/trailing whitespace is refused as non-canonical.
  - `ValueObject/SearchAlertId`, `ValueObject/SubscriberId` — `use UuidIdShape;` + `malformed()`
    hooks; join `UuidIdShapeTest`'s ring.
- **Exceptions:** `InvalidAlertCriteria` (one fixed message; no input echoed), `InvalidSearchAlertId`,
  `InvalidSubscriberId`, `SearchAlertAlreadyExists`, `TooManySearchAlerts`, `NotTheSubscriber`,
  `SearchAlertNotFound`.
- **Domain events:** none (D10).
- **Ports:**
  - `Port/SearchAlertRepository` — `nextIdentity()`; `get(SearchAlertId)` (→ `SearchAlertNotFound`);
    `save(SearchAlert)` (→ `SearchAlertAlreadyExists` on the N-4 conflict); `remove(SearchAlertId)`
    (absent = no-op); `countFor(SubscriberId): int`; `existsFor(SubscriberId, string $criteriaKey):
    bool`; `ownedBy(SubscriberId): list<SearchAlert>` (newest first, one statement).
  - `Port/SearchCriteria` — `keptOf(AlertCriteria): array` (D4).

## Application layer — `App\Application\Notification`

- **`SubscribeToSearch`** (`final readonly`, no defaults): `string $subscriberId`, `?string $category`,
  `array $filters`, `array $ranges`, `array $price`, `?string $text` (the `BrowseListings` shapes, no
  page). **Handler** (`SearchAlertRepository`, `Clock`): `AlertCriteria::fromQuery()` (N-2/N-3) →
  `SubscriberId` → `countFor`, `existsFor` → `SearchAlert::subscribe(nextIdentity(), …,
  clock->now())` → `save()`. The controller parses criteria once before the limiter (D12); the handler
  parses again — parsing is pure (the `firstMessage()` precedent).
- **`CancelSearchAlert`** (`string $alertId`, `string $subscriberId`). **Handler**
  (`SearchAlertRepository`): `SearchAlertId` (malformed → `SearchAlertNotFound`) → `get()` →
  `assertCancellableBy()` → `remove()`.
- **`ListSearchAlerts`** (`string $subscriberId`) — a query. **Handler** (`SearchAlertRepository`,
  `SearchCriteria`): `ownedBy()` → for each alert `['alert' => $a, 'dropped' =>
  $a->criteria()->droppedFrom($this->search->keptOf($a->criteria()))]`. No transaction, no lock (D4,
  ADR-0023 D6 — each statement its own snapshot; a stale marker for one page view is accepted).
- **Idempotency:** subscribe — N-4 + index; cancel — a repeat is the 404 (accepted, AC-20).

## Infrastructure layer

- **Persistence** (`Infrastructure/Notification/Persistence/Doctrine/`):
  - `mapping/SearchAlert.orm.xml` — table `notification_search_alert`: `id`
    (`notification_search_alert_id`, `<generator strategy="NONE"/>`), `subscriber_id`
    (`notification_subscriber_id`), `criteria` (`notification_alert_criteria`), `criteria_key`
    (`string`, length 64), `created_at` (`datetimetz_immutable`); `<unique-constraint
    name="uniq_notification_search_alert_subscriber_criteria" columns="subscriber_id,criteria_key"/>`.
    A **new** `doctrine.orm.mappings` block `Notification` (ADR-0007).
  - DBAL types `Type/SearchAlertIdType`, `Type/SubscriberIdType`, `Type/AlertCriteriaType`
    (**extends `JsonbType`**; to DB `toQuery()`, to PHP `fromQuery()`) → `doctrine.dbal.types`.
  - `DoctrineSearchAlertRepository` (implements the port, no `ServiceEntityRepository`, UUIDv7):
    `get()` and `ownedBy()` via the EM (DQL `WHERE a.subscriberId = :s ORDER BY a.createdAt DESC,
    a.id DESC` — one statement, filtered, mutation (o)); `save()` via DBAL `INSERT … ON CONFLICT
    (subscriber_id, criteria_key) DO NOTHING` with the registered type names, `0` rows →
    `SearchAlertAlreadyExists` (D7); `remove()`, `countFor()`, `existsFor()` via DBAL.
- **Search:** `Http/BrowseParameters` (D8, `fromArray()` + `survivingOf()`), `BrowseController` uses
  both; `Integration/SearchCriteriaForNotification` (D4) — `SearchIsolationTest`'s write/select-star
  scans apply to it.
- **Catalog read model:** `DbalAttributeSchema::attributeLabels(list<string> $ids): array<string,
  array{label: string, unit: ?string}>` (D9) — empty input issues no statement; non-UUID ids filtered
  out **before** the `IN` (a uuid cast error would be a 500 — the `keep` footgun).
- **HTTP / UI** (`Infrastructure/Notification/Http/Controller/SearchAlertController`):
  - `GET /alerts` — `ListSearchAlerts` → one label read pass → view rows (description, "View search"
    = `path('app_browse', criteria.toQuery())`, created date, Cancel form, Paused reason built from
    `dropped` + labels, D9 fallback wording) → `notification/alerts.html.twig`.
  - `POST /alerts` — `isCsrfTokenValid('search-alert-subscribe', …)` → `BrowseParameters::fromArray(
    $request->request->all())` → `AlertCriteria::fromQuery()` (422) → limiter (429) → handler;
    `SearchAlertAlreadyExists` → 303 + "already" flash; `TooManySearchAlerts` → 422. Every 422/429
    renders the `/alerts` list with a root error (the same template).
  - `POST /alerts/{id}/cancel` — CSRF id `search-alert-cancel-<id>`; `SearchAlertNotFound` /
    `NotTheSubscriber` → one 404; 303 + flash.
  - `templates/search/_alert_slot.html.twig` — D5: `search|filter((v, k) => k != 'page')` empty →
    nothing; `is_granted('IS_AUTHENTICATED')` → the form (a recursive macro emitting hidden inputs for
    `f`/`r`/`price`), else the overlay link. Still receives `search` and nothing else.
  - `templates/listing/profile.html.twig` (`ProfileController`) — one link to `/alerts`.
  - Minimal styles in an existing public partial (`.search-alert-subscribe`, `.alert-list`,
    `.alert-paused`).
- **Async / schedule:** none.
- **Rate limiting:** `rate_limiter.yaml` gains `search_alert_subscribe` with the house-style comment;
  `ClearsRateLimiters` docblock inventory updated.
- **Security:** one anchored `access_control` line `^/alerts(/|$)`.
- **DI wiring:** `services.yaml` — `SearchAlertRepository` → `DoctrineSearchAlertRepository`,
  `SearchCriteria` → `SearchCriteriaForNotification`. Ports land **with** their adapters (lazy-service
  footgun).

## Interface boundary & input contract

| Surface | Accepts | Rejects |
|---|---|---|
| `POST /alerts` | `ROLE_USER`; `_token`; `category`, `f[<uuid>][]`, `r[<uuid>][min\|max]`, `price[currency\|min\|max]`, `q` — any other field ignored (incl. `page`, `subscriber_id`) | bad token 422; malformed/empty/hostile shape 422; cap 422; limiter 429; duplicate → 303 "already" |
| `GET /alerts` | `ROLE_USER` | anonymous → `/login` |
| `POST /alerts/{id}/cancel` | `ROLE_USER` subscriber; `_token` | other/unknown/malformed → 404; bad token 422; `GET` 405 |
| `AlertCriteria::fromQuery` | D2's shapes: UUIDs (any case), values UUID or `yes`/`no`, bounds `-?[0-9]{1,18}` (price `[0-9]{1,7}`), currency `[A-Z]{3}`, text 1–100 chars no `\p{Cc}` no edge whitespace, blank bound = absent, ≤ 20 attributes, ≤ 50 values each, non-empty | everything else (AC-2) |
| `AlertCriteria::droppedFrom` | any `toQuery()`-shaped array, incl. `[]` and `f` keys with `[]` | — (never throws) |
| `SearchCriteria::keptOf` | an `AlertCriteria` | — (reads only; unknown category → `[]`) |
| `SearchAlertRepository::save` | a new alert | N-4 conflict → `SearchAlertAlreadyExists` |

**What slice 14 relies on (the contract this slice freezes):** `AlertCriteria::toQuery()` is the
browse URL's surviving parameters; `SearchCriteria::keptOf()` + `droppedFrom()` is the one definition
of dormant. Slice 14's matching adapter takes the same `FilterRequest::parse()` → `facetSchemaFor()`
→ `resolve()` path (the code in `SearchCriteriaForNotification`, which it may extend), adds its id
filter, and matches a dormant alert to nothing. Neither side defines "matches" or "dormant" twice.

## Data & migrations

- **New table** `notification_search_alert` (from `make migration.make`): `id uuid PRIMARY KEY`,
  `subscriber_id uuid NOT NULL`, `criteria jsonb NOT NULL`, `criteria_key varchar(64) NOT NULL`,
  `created_at timestamptz NOT NULL`; `UNIQUE (subscriber_id, criteria_key)`. **No other index**: the
  list, the count and the dedupe all lead with `subscriber_id`; cancel is PK. **No FK** (ADR-0009).
  **No email, no token, no paused column** (AC-23).
- Why `criteria_key` and not a unique index on `criteria`: a btree entry is capped at ~2.7 kB and a
  20 × 50-UUID criteria is ~36 kB; an expression index re-diffs forever (CLAUDE.md). The
  persisted-key precedent is `label_key` (ADR-0017).
- **No change to existing tables, no backfill.** Deploy: migrate before or with the code; only
  `/alerts…` touches the table.
- **GDPR / erasure:** `notification_search_alert` holds *who wanted to be told about what* — on the
  erasure list (ADR-0009 amendment).

## Test plan

- **Domain unit (no kernel):** `AlertCriteriaTest` (AC-1, AC-2, AC-4), `AlertCriteriaMirrorTest`
  (AC-3 — reads Search's constants; tests may cross contexts), `SearchAlertTest` (AC-5…AC-7),
  `UuidIdShapeTest` ring + `SearchAlertId`, `SubscriberId`.
- **Functional (DAMA, `ClearsRateLimiters`):**
  - `AlertSlotTest` — AC-8, AC-9 (and `BrowseUiTest`'s slot assertion replaced);
    `IntendedActionRedirectTest` gains AC-11's case.
  - `SubscribeToSearchTest` — AC-10, AC-12…AC-18 (limiter via `limiter.search_alert_subscribe`; Bob on
    the same client IP; AC-12's backstop through the repository service).
  - `SearchAlertListTest` — AC-19, AC-20 (`QueryRecordingStatement` for the budget; `mintToken()`;
    normalised 404 parity).
  - `PausedAlertTest` — AC-21…AC-23 (archive, restore, move, delete, hard delete through the real
    Catalog handlers; `information_schema`; the source scan; the write-statement scan).
  - `SearchAlertPrivacyTest` — AC-24; `NotificationIsolationTest` — AC-25; AC-26 scans + the existing
    browse suite.
- **Performance:** none on `/browse`. `/alerts` bounded at 1 + 2N + 3 (AC-19).

## Risks / open questions

1. **The slot puts per-viewer content inside `<main>`.** Symfony randomises CSRF tokens per render, so
   two renders of one signed-in 0-result page are not byte-identical. `BrowseUiTest` AC-1 (navigation
   vs fetch) is **anonymous** and stays green; a future signed-in byte-equality test must normalise
   `_token`. Recorded in the ADR-0028 amendment.
2. **`/alerts` costs up to 44 statements at the cap.** Each `facetSchemaFor()` is a lineage query
   over a small tree — milliseconds, signed-in only, no `/browse`-style abuse surface. D9's
   `ponytail:` names the batching upgrade.
3. **Born paused.** A schema change between rendering `/browse` and pressing the button stores an
   alert Search no longer keeps in full; `/alerts` shows it paused at once. Accepted.
4. **`AlertCriteria` vs `SearchTerms` formats.** `q` is stored as Search's surviving terms; a forged
   `q` Search would reshape shows as *"your search text can no longer be used"* — paused, never
   broader.
5. **Hard-deleted options leave alerts paused forever** (D4), with the fallback wording. Accepted.
6. **Cap overshoot** (D7) — two tabs at 19 → 21. Accepted, `ponytail:` comment.
7. **ADR work (T0):** **new ADR-0033** — *Search alerts: a Notification context, criteria as the
   browse URL's surviving parameters, dormant not pruned and shown as derived "Paused"* (D1–D14 with
   alternatives; "Search drops, Notification refuses"; the one-definition rule for dormant; one line:
   *the unsubscribe token is deferred to `search-alert-match`, owner 2026-12-03*). Dated amendments:
   **ADR-0009** (erasure list + `notification_search_alert`; `SearchAlertId`/`SubscriberId` in the
   `UuidIdShape` ring), **ADR-0012** (cancel is the first *member-initiated* delete — the same licence;
   the authz rule stays in the aggregate), **ADR-0015** (`^/alerts` protected; the first overlay
   trigger whose target is a `/browse` URL with a query), **ADR-0019** (Notification's local ids; the
   `SearchCriteria` port with its adapter in `Infrastructure/Search/Integration` — Search's first;
   the list page as a UI crossing into Catalog's read model, `attributeLabels()`), **ADR-0022**
   (dormancy extended to alerts, N-8 — derived, shown, never stored, wakes on restore), **ADR-0023**
   (`BrowseParameters` with `survivingOf()` shared by the browse page and Notification's adapter; one
   definition of "what Search keeps"), **ADR-0028** (the slot filled; per-viewer content in `<main>`,
   Risk 1). **Constitution: no change** — §4 already names `Notification`/`SearchAlert`; §8's
   "rate-limit alert creation" is D12.

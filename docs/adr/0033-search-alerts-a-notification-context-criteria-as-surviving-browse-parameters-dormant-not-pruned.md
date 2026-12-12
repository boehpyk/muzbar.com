# ADR-0033: Search alerts — a `Notification` context; criteria are the browse URL's surviving parameters; refused, not dropped; dormant, not pruned

- **Status:** Accepted
- **Date:** 2026-12-03
- **Established by** the `search-alert-subscribe` slice ([spec](../specs/archive/search-alert-subscribe/feature-spec.md)
  Q1–Q10; [plan](../specs/archive/search-alert-subscribe/technical-plan.md) D1–D14; owner approved every
  recommendation, 2026-12-03, after moving the unsubscribe token to slice 14 and adding a derived
  "Paused" marker) — Phase 2 item 13.
- **Amends** ADR-0009, ADR-0012, ADR-0015, ADR-0019, ADR-0022, ADR-0023 and ADR-0028 — see the dated
  2026-12-03 amendments at the foot of each. **Constitution: no change** — §4 already names
  `Notification` / `SearchAlert`, and §8's "rate-limit alert creation" is decision 12.

## Context

PRD US-5 / FR-6: a member subscribes to a highly granular search and is told when a matching
instrument is published. Item 13 is the subscription half; item 14 (`search-alert-match`) is matching
and mail. Forces:

- **Search has no aggregate, by design** (ADR-0023): it writes nothing. An alert is a member's write
  with rules (one per search, a cap, only the owner cancels).
- **The URL is already the complete state of a search** (ADR-0028), and `BrowseController` already
  rebuilds the *surviving query* — what Search kept of a request after dropping what it could not use.
- **Search's read policy is "drop what you cannot use"** (S-5): a hostile URL costs one page view a
  slightly broader result. Applied to an alert, a dropped criterion broadens **every future mail**.
- **The schema drifts** (ADR-0022): options and attributes are archived and restored, categories
  move. An alert written today may name things Search no longer keeps tomorrow — and may again later.
- **The learning goal:** the first code in a fourth bounded context, and a second context in which
  ADR-0022's dormancy rule must hold without a second definition of it.

## Decision

1. **A new bounded context, `Notification`, with one aggregate, `SearchAlert` (D1).** Its Domain and
   Application import only themselves and `App\Domain\Shared`; `NotificationIsolationTest` proves it
   (Deptrac enforces layers, not contexts).
2. **`AlertCriteria` is the browse URL's surviving parameters, typed and canonical (D2).** `category`,
   `f`, `r`, `price`, `q` — no page, no kind. Stored as exactly `toQuery()` in `jsonb`, so one parser,
   `fromQuery()`, serves the POST and hydration. Ids inside it are validated strings, not id VOs
   (`ponytail:` promote if Notification ever handles one alone). Canonical (lower-cased ids, sorted
   keys and values, blank bounds absent), so `key()` = SHA-256 of its JSON identifies "the same
   search" — a dedupe key, `label_key`'s precedent (ADR-0017). Bounds mirror Search's
   (`AlertCriteriaMirrorTest`). Notification does **not** check Search's facts (currency allow-list,
   category exists, option belongs to attribute, kind fits); a forged criterion that fails them pauses
   the forger's own alert.
3. **Search drops, Notification refuses (D3).** `FilterRequest::parse()` never throws;
   `AlertCriteria::fromQuery()` throws `InvalidAlertCriteria` on anything malformed. Honest input is
   the surviving query, which never trips it. Both call sites carry a comment naming the other — the
   contradiction is the point (CLAUDE.md: *when a new file deliberately contradicts an existing one,
   the contradiction needs the comment*).
4. **Dormant, not pruned — with one definition (D4, N-8; owner 2026-12-03).** Criteria are written
   once and never rewritten. Notification's port `SearchCriteria::keptOf(AlertCriteria): array` asks
   Search *what it keeps of these criteria against today's schema*; its adapter,
   `Infrastructure/Search/Integration/SearchCriteriaForNotification`, runs `FilterRequest::parse()` →
   `facetSchemaFor()` → `FacetedQuery::resolve()` → `BrowseParameters::survivingOf()` (plus an `f`
   key with `[]` for a facet whose every value was dropped). `AlertCriteria::droppedFrom($kept)`
   compares. **Dormant ⇔ `[] !== droppedFrom(keptOf(criteria))` — the only definition**, used by
   `/alerts` for "Paused" now and by slice 14 to match a dormant alert to nothing. The comparison is
   in the Domain because it can be wrong (ADR-0012 d.2); *what Search keeps* stays Search's.
   **Never stored**: no column, flag, cache or job — restore or an undone move un-pauses with no code.
5. **Signed in only; subscribed by a POST from the 0-result slot (D5).** Anyone else gets an overlay
   trigger whose `_target_path` is the search itself (`path('app_browse', search)`). No GET
   subscribes (ADR-0015's accepted risk). The slot renders only when the surviving query minus `page`
   is non-empty (N-3 at the door).
6. **Cancel is a delete, by the subscriber only (D6).** ADR-0012's licence: no one reads a cancelled
   alert, so no "active" predicate exists to copy. The rule that can be wrong is *who* —
   `SearchAlert::assertCancellableBy()` (N-7). Slice 14's unsubscribe link is a second door to the
   same `remove()`.
7. **N-4 and N-5 decided by the aggregate on facts; an index backstops N-4; nothing locks (D7).**
   `subscribe(…, int $held, bool $sameHeld, …)` checks N-4 (one alert per criteria) **before** N-5
   (`MAX_ALERTS = 20`). `UNIQUE (subscriber_id, criteria_key)`, and `save()` is `INSERT … ON CONFLICT
   DO NOTHING` via DBAL (zero rows → `SearchAlertAlreadyExists`) — never an EM flush, which a unique
   violation would close. N-5 has no index and no lock: two tabs at 19 may make 21 (`ponytail:`
   names a per-subscriber advisory lock).
8. **One shape parser and one surviving-query builder: `Infrastructure/Search/Http/BrowseParameters`
   (D8).** `fromArray()` (the browse controller's shape statics, moved) and `survivingOf()` (its
   surviving-query block, moved) — used by `BrowseController`, by `SearchAlertController` and by the
   adapter. "The search the member saw" and "what Search keeps of an alert" are built by the same
   lines.
9. **`/alerts`: one hydration, one Search resolution per alert, labels once (D9).** Budget
   1 + 2N + 3 ≤ 44 statements at the cap, the user refresh excluded. Resolving per alert keeps it the
   **same** path slice 14 uses (`ponytail:` batch by category if it ever shows in the slow log). Labels
   are a UI crossing into Catalog's read model, including a new `DbalAttributeSchema::attributeLabels()`.
10. **No domain event (D10).** Nothing reacts to create or cancel; slice 14 listens to
    `ListingPublished`.
11. **The subscriber is an id; the address is never copied (D11).** Signed in ⇒ verified; slice 14's
    delivery adapter in `Infrastructure/Identity/Integration` reads the address at send time
    (ADR-0030's "a port names a need, not data").
12. **One limiter, keyed by user id, after validation (D12).** `search_alert_subscribe`, 10/hour,
    consumed after CSRF → shapes → `fromQuery()` (ADR-0030 d.7's order). No limiter on cancel or on
    `GET /alerts`.
13. **Routes (D13).** `GET`/`POST /alerts`, `POST /alerts/{id}/cancel`: `#[IsGranted('ROLE_USER')]`
    **and** an anchored `^/alerts(/|$)` rule; no route `requirements`; subscriber id from the session
    only; someone else's, unknown and malformed ids are one 404.
14. **The unsubscribe token is deferred to `search-alert-match`, owner 2026-12-03 (D14).**

## Alternatives

- **Alerts in `Search`.** Search has no aggregate by design (ADR-0023); an alert is a write with
  rules. Rejected.
- **Alerts in `Identity`** (a member's preference). Identity would depend on Search's vocabulary; an
  alert's lifecycle has nothing to do with accounts. Rejected.
- **Alerts in `Listing`** (where the renewal reminder lives, ADR-0032). That was a reminder *about a
  listing*; an alert is about a *search*, by someone who may have no listing. Rejected.
- **Id VOs for the ids inside the criteria.** Three more `UuidIdShape` classes for references never
  passed around alone. Rejected (`ponytail:`).
- **A unique index on `criteria`.** A btree entry caps at ~2.7 kB (a full criteria is ~36 kB); an
  expression index re-diffs forever. Rejected for the persisted `criteria_key`.
- **Drop malformed criteria silently** (Search's read policy). The alert broadens. Rejected (decision 3).
- **Prune alerts on archive, delete or move.** Catalog's handlers would write Notification's table or
  call its port — a new accretion point — for a lossy outcome an undo cannot reverse. Rejected.
- **A Catalog guard** ("cannot archive an option an alert names", C-25's shape). An alert is a wish,
  not data; a paused alert tells its member instead. Rejected.
- **A Notification-side check** (`archived_at IS NULL` joins from `/alerts`). A second definition of
  dormant that misses every cause it did not list — a move out of the lineage archives nothing.
  Rejected.
- **A stored `paused` flag.** Late by construction and needs a job; C-22's argument. Rejected.
- **A batched `/alerts` resolution.** Cheaper, but a second implementation of "what Search keeps".
  Rejected until measured.
- **A `SearchAlertCreated` event; a confirmation mail.** No consumer; the mail is a non-goal (Q7).
  Rejected (YAGNI, ADR-0030 d.5).
- **Subscribe by GET after sign-in.** ADR-0015's accepted risk forbids a GET acting for the signed-in
  user. Rejected.

## Consequences

- **Easy:** slice 14 inherits a frozen contract — `toQuery()` is the browse URL; `keptOf()` +
  `droppedFrom()` is dormant; it extends the adapter's path with an id filter and defines neither
  "matches" nor "dormant" twice. Archive/restore and moves need no Notification code. An alert's
  "View search" link is just `path('app_browse', criteria.toQuery())`.
- **Hard / watched:**
  - **A change to the browse URL's shape is a change to stored alerts.** `BrowseParameters` and
    `AlertCriteria::fromQuery()` must move together, and existing `jsonb` rows must still parse.
  - **Search's bounds are mirrored** — `AlertCriteriaMirrorTest` fails on drift; a drift would make an
    honest alert born paused.
  - **A hard-deleted option leaves an alert paused for good**, with fallback wording. Accepted.
  - **Born paused** — a schema change between render and press stores an alert Search no longer keeps
    in full; `/alerts` shows it paused at once. Accepted.
  - **Per-viewer content inside `<main>`** on a signed-in 0-result page — CSRF tokens differ per
    render; a signed-in byte-equality test must normalise `_token` (ADR-0028 amendment).
  - **`notification_search_alert` is on the erasure list** (ADR-0009 amendment); no FK, orphans
    possible.
  - **Cap overshoot** under concurrent tabs, bounded at a few rows. Accepted.

## Amendment, 2026-12-04 — N-9…N-11; N-7's second door; slice 14's deferrals discharged

Recorded by the `search-alert-match` slice ([ADR-0034](./0034-search-alert-matching-enqueue-only-listener-one-fragment-one-notice-derived-unsubscribe.md)).

1. **N-9:** a dormant alert matches nothing — decided by `droppedFrom(keptOf())` before Search is
   asked whether it matches. **N-10:** a member is never told about their own listing. **N-11:** a
   member is told about a listing at most once, however many of their alerts match and however often
   it is published — kept by `AlertNotices::once()`'s key.
2. **N-7 gains a second door: the holder of the alert's unsubscribe link** (a derived HMAC token,
   ADR-0034 d.10). `UnsubscribeFromSearchAlertHandler` trusts its caller to have verified it.
3. **The deferrals:** the token was built as recommended (derived, Infrastructure); renew and edits
   fire nothing, publish-again after withdraw is re-evaluated and de-duplicated by N-11; text alerts
   match exactly only (S-20).

## Amendment, 2026-12-12 — `near` in `AlertCriteria` (N-12)

Recorded by the `search-near` slice ([ADR-0040](./0040-search-near-a-snapped-centre-and-a-fixed-radius-haversine-in-the-one-fragment.md)).

1. **N-12:** criteria may hold `near: {lat, lng, km}` — all three or none; `lat`/`lng` at most two
   decimals, printed `%.2F`; `km` digits. Partial or malformed is refused, never dropped.
2. It is appended **after `q`** and absent when absent, so every pre-existing criteria keeps its
   `toQuery()` and `key()` byte for byte (Q0's literal passes; no `criteria_key` backfill).
3. Range and radius are Search's facts: a forged one is dropped by Search, so the alert is Paused
   (`droppedFrom()` kind `near`, "the distance filter can no longer be used") and matches nothing.
4. A stored alert may now hold a **grid-snapped position of its subscriber**; the row is already on
   the erasure list.

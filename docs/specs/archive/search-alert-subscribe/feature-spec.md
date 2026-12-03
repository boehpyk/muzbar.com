# Feature Spec: search-alert-subscribe

> The *what & why*. Disposable: it dies once the feature ships and its behaviour lives in tests +
> code. Make it **executable** (measurable, enumerated), not pretty. Must not contradict the
> [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `search-alert-subscribe`, Phase 2 item **13 of 15**, the first slice of "Subscribe to
  this Search" (item 14, `search-alert-match`, is the second: matching, mail and the unsubscribe link)
- **Bounded context(s):** **`Notification`**, which is **new**: its first aggregate,
  **`SearchAlert`**, its first value object, its first ports, and its first table. Constitution §4
  already names it (*"saved searches + their alert mail — `SearchAlert`"*), so the context map does
  not change. **`Search`**: no Domain or Application change; Infrastructure gains `BrowseParameters`
  (the browse URL's shapes and its *surviving query*, moved out of `BrowseController`, plan D8) and
  `Integration/SearchCriteriaForNotification`, the adapter of Notification's `SearchCriteria` port
  (plan D4); the empty alert slot gets its content. **`Catalog`**: one read-model method
  (`DbalAttributeSchema::attributeLabels()`) for the alert list's labels. **No `Listing` or `Identity`
  change.**
- **Related PRD items:** US-5 (*"subscribe to a specific, highly granular search query … notified the
  moment a matching instrument is published"*), FR-6 (*"capture search filter configurations alongside
  a user's verified email"*), §6 roles (*"manage alert notifications"*), Constitution §8 (*"rate-limit
  alert creation"*).
- **Governing ADRs:** [ADR-0007](../../adr/0007-persistence-conventions-for-domain-aggregates.md)
  (XML mapping, DBAL types, `jsonb`, UUIDv7), [ADR-0008](../../adr/0008-domain-events-recorded-on-the-aggregate.md)
  (no event this slice, plan D10), [ADR-0009](../../adr/0009-email-verification-tokens-modelled-in-the-domain.md)
  (reference by id, no FK, erasure list, `UuidIdShape` — **amended**),
  [ADR-0012](../../adr/0012-challenge-retention-and-recurring-background-work.md) (an aggregate governs
  transitions, not its non-existence — cancel is a delete, plan D6 — **amended**),
  [ADR-0015](../../adr/0015-intended-action-redirect-and-login-overlay.md) (overlay trigger, no GET
  writes — **amended**), [ADR-0019](../../adr/0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md)
  (own words, local id copies, adapter with the owner, UI crossings — **amended**),
  [ADR-0022](../../adr/0022-schema-drift-archive-reserved-names-dormant-values.md) (L-17 dormancy —
  **extended to alerts**, plan D4), [ADR-0023](../../adr/0023-search-is-a-read-only-projection-over-catalog-and-listing-tables.md)
  / [ADR-0028](../../adr/0028-search-page-enhanced-by-re-requesting-itself-the-url-is-the-state.md)
  (the URL is the state; the slot — **amended**), [ADR-0030](../../adr/0030-seller-contact-relay-an-enquiry-in-listing-relayed-through-a-port-that-delivers.md)
  (limiters keyed by id, after validation), and **ADR-0033** (new, task T0).
- **Status:** **Approved 2026-12-03** — owner decided dormant-not-pruned, the unsubscribe token (deferred
  to slice 14) and the paused marker (yes, derived); Q1–Q10 approved as recommended
- **Date:** 2026-12-03

> **What this slice teaches, beyond the feature.**
>
> 1. **A new bounded context, on purpose small.** Notification owns *muzbar telling a member
>    something they asked to be told*. Its first aggregate holds a member's id and a search — in its
>    own words, with its own id types — and imports nothing from Search, Listing or Identity. Where it
>    needs Search's judgement it states the need as its own port; the adapter lives with Search.
> 2. **An alert is a saved URL, typed.** ADR-0028 made the browse URL the whole state of a search.
>    `AlertCriteria` is that URL's parameters, canonical, in Notification's words. Search's own parser
>    reads them back, so **"what Search keeps" has exactly one definition** — Search's.
> 3. **Search drops, Notification refuses.** A malformed filter on `/browse` is dropped silently: one
>    page view shows a little more. Dropped from an *alert*, it would broaden **every future mail**. Same
>    input, opposite policy, because the cost of a wrong answer is different.
> 4. **Dormant, not pruned — L-17 in a second context, and visible.** An alert whose option is later
>    archived is not rewritten, deleted or broadened: it is **paused**, and "Your search alerts" says
>    so, naming what went away. *Paused* is derived on every read — never a column — so restoring the
>    option un-pauses it with no code.
> 5. **The aggregate decides on facts; the index is the backstop; no lock.** "One alert per search per
>    member" and "at most 20" are cross-instance rules (ADR-0016's shape), but a member racing
>    themselves is the only race — so the dedupe has a unique index and the cap accepts an overshoot.

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Search alert** (`SearchAlert`) | A member's standing request: *"email me when a listing matching this search is published."* An aggregate: id, subscriber, criteria, created-at. Immutable once made; cancelled by deleting it. | a "saved search" bookmark (no mail); a "subscription" (Billing's word, paid) |
| **Subscriber** (`SubscriberId`) | The signed-in — therefore verified — member who owns an alert. Notification's local copy of a user id (ADR-0019 d.1). The address is **never** copied: slice 14 reads it at delivery. | "user" (Identity's word); "buyer" (Listing's) |
| **Criteria** (`AlertCriteria`) | The search an alert stands for, as the browse URL's **surviving** parameters spell it — category, `f`, `r`, `price`, `q` — canonical (ids lower-cased, keys and values sorted, values de-duplicated). No page. | a `FilterRequest`/`FacetedQuery` (Search's types; Notification never imports them) |
| **Criteria key** | `AlertCriteria::key()`: the SHA-256 hex of the canonical criteria. Same search ⇔ same key. Stored beside the criteria for the dedupe index (the `label_key` precedent). | — |
| **Kept criteria** | What Search keeps of an alert's criteria when it resolves them against **today's** active schema — `SearchCriteria::keptOf()`, i.e. Search's own `FilterRequest::parse` → `facetSchemaFor` → `FacetedQuery::resolve`, read back as a surviving query. | the stored criteria (never rewritten) |
| **Dropped criterion** | A part of the stored criteria missing from the kept criteria: the category, an attribute, an option, the price filter or the text. `AlertCriteria::droppedFrom($kept)` — the one definition. | an archived row (one *cause* of a drop, not the definition) |
| **In force / dormant ("Paused")** | An alert is **in force** when nothing is dropped; otherwise it is **dormant** — it will match nothing (slice 14), never a broader search — and "Your search alerts" shows it as **Paused** with the dropped item's label. Derived on read; **never stored**. A restored option or an undone move un-pauses it. | L-17's dormant *values* (Listing) — same idea, other context; "cancelled" (deleted) |
| **Cancel** | Deleting an alert, from "Your search alerts", by its subscriber. | "pause" (not a member action — paused is derived) |

## User story

As a **signed-in member whose search found nothing**, I want **to ask muzbar to email me when a
matching listing is published** so that **I do not have to keep searching for gear that is not here
yet**.

As a **member with alerts**, I want **to see my alerts, see which ones can no longer fire and why, and
cancel any of them** so that **I know what I will be mailed about**.

## In scope

- **The alert slot** (`templates/search/_alert_slot.html.twig`, 0-result `/browse` only, ADR-0028),
  rendered **only when the surviving search has at least one criterion** (N-3):
  - anonymous → one link *"Sign in to get an email when a match is listed"*, the ADR-0015 overlay
    trigger `/login?_target_path=<this browse URL>` with `data-auth-overlay`;
  - signed in → `form.search-alert-subscribe[method=post][action="/alerts"]`: hidden inputs carrying
    the surviving query exactly (`category`, `f[<attr>][]`, `r[<attr>][min|max]`,
    `price[currency|min|max]`, `q`; **never `page`**), a CSRF token, and a button *"Email me when a
    match is listed"*.
- **`POST /alerts`** (`ROLE_USER`): CSRF → shapes (`BrowseParameters`) → criteria parsed
  (`AlertCriteria::fromQuery()`, refuse-don't-drop) → limiter `search_alert_subscribe` (10/hour,
  key = user id) → `SubscribeToSearch`. Success → 303 `/alerts`, flash *"We'll email you when a
  matching listing is published."* Duplicate → 303 `/alerts`, flash *"You already have this alert."*
- **`GET /alerts`** (`ROLE_USER`) — *"Your search alerts"*: one entry per own alert, newest first —
  a description (category name · each filter as *Label: values* or *Label: min–max unit* · *Price: …
  CUR* · *“text”*), the created date, a **"View search"** link to `/browse` with the criteria, a
  **Cancel** button and, when the alert is dormant, a **Paused** marker with its reason (below).
  Empty state with a link to `/browse`. Writes nothing.
- **The Paused marker**, derived per alert on every `GET /alerts` through Search's own resolution
  (`SearchCriteria::keptOf()` + `AlertCriteria::droppedFrom()`), with one reason line:
  - category dropped → *"Paused — this category no longer exists"* (the only reason shown then);
  - attribute dropped → *"Paused — ‘Brand’ is no longer a filter here"*;
  - option dropped → *"Paused — ‘Fender’ is no longer offered"*;
  - price dropped → *"Paused — prices in SEK are no longer searchable"*;
  - text dropped → *"Paused — your search text can no longer be used"*;
  - several dropped → the reasons joined with `; ` in that order; a label with no Catalog row →
    *"a filter that no longer exists"* in its place.
- **`POST /alerts/{id}/cancel`** (`ROLE_USER`, the alert's subscriber only; CSRF) → 303 `/alerts`,
  flash *"Alert cancelled."* Paused alerts cancel the same way.
- **`/profile`** gains one link, *"Your search alerts"* → `/alerts`.
- **Domain:** `SearchAlert` (N-1…N-8), `AlertCriteria` (incl. `droppedFrom()`), `SearchAlertId`,
  `SubscriberId`; ports `SearchAlertRepository`, `SearchCriteria`.
- **ADR-0033** + amendments (plan Risk 7).

## Non-goals (explicit, hold the line)

- **No matching and no mail** — no listener on `ListingPublished`, no `SearchPort` id filter, no alert
  mail. All slice 14.
- **No unsubscribe link or token** (owner, 2026-12-03 — deferred to slice 14 with the first mail; the
  recommended design is recorded in the task list's *Deferred* section). In this slice an alert is
  cancelled only from "Your search alerts".
- **Paused is never stored** — no column, no flag, no cache, no job that marks alerts.
- **No pruning** of alerts on archive, delete or move of a category, attribute or option. No Catalog
  guard that counts alerts (plan D4) — Catalog does not learn that Notification exists.
- **No editing** an alert (N-6): cancel and subscribe again. No "fix this paused alert" action.
- **No anonymous / email-only subscription** (the roadmap's "signed-in, therefore verified").
- **No confirmation mail** on subscribe (Q7), no digest, no frequency setting, no per-alert mute.
- **No alert expiry or retention job** (Q8). On the erasure list instead.
- **No slot on non-empty results pages** (Q6) and no "Save this search" anywhere else.
- **No change** to what `/browse` finds, counts or accepts; no change to `SearchPort`,
  `FilterRequest`, `FacetedQuery`; no change to `/browse`'s limiter.

## Acceptance criteria (the Definition of Done checklist)

Fixture: category **Guitars › Basses** (leaf) and a second root **Keys**. **Body wood** (choice:
*Alder*, *Ash*) is defined on **Guitars** (inherited by Basses); **Brand** (choice: *Fender*,
*Squier*), **Left-handed** (boolean) and **Strings** (number, unit *strings*) on **Basses**. One
published listing in Basses: Squier, 4 strings, 300 EUR. **Q0** = the 0-result browse query *Basses ·
Brand: Fender · Strings 5–6 · price EUR ≤ 800 · q "jazz"*. **Ann** and **Bob** are verified members.
Every functional test uses `ClearsRateLimiters`.

### Value object — `AlertCriteria` (Domain unit, no kernel)

- [ ] **AC-1 (accepted, canonical)** — `AlertCriteria::fromQuery()` on Q0's surviving parameters
      returns criteria whose `toQuery()` holds the same category, `f`, `r`, `price` and `q` (bounds as
      digit strings). Two inputs differing **only** in key order, value order, upper-case UUID hex and
      repeated values give `equals()` criteria with the same `key()`; a change of any one id, value,
      bound, currency or the text gives a different `key()`. `key()` is 64 lower-case hex characters.
      `fromQuery(toQuery(x))` equals `x`. Blank bounds (`''`) are absent.
- [ ] **AC-2 (refused — never dropped)** — `InvalidAlertCriteria` for each of: a malformed category;
      an attribute key that is not a UUID; a value that is neither a UUID nor exactly `yes`/`no`
      (`YES`, `true`, `"<uuid>\n"`); a bound `1.5`, `+3`, `" 3"`, `"3\n"` or 19 digits; a range left
      with no bound; an inverted range (min > max); one attribute in both `f` and `r`; a price with no
      currency but a bound; a currency `eur`, `EURO`, `""`; a price bound `-1` or 8 digits; an
      inverted price; text that is blank, has leading/trailing whitespace, is over 100 characters,
      holds a `\p{Cc}` character or is invalid UTF-8; 21 distinct attributes; 51 values on one
      attribute; and **empty criteria** (N-3). The message is a fixed sentence and contains no part
      of the input.
- [ ] **AC-3 (bounds mirror Search's)** — `AlertCriteriaMirrorTest`:
      `AlertCriteria::MAX_ATTRIBUTES === FilterRequest::MAX_ATTRIBUTES`, `MAX_VALUES ===
      FilterRequest::MAX_VALUES`, `MAX_TEXT_LENGTH === SearchTerms::MAX_LENGTH` (the
      `CurrencyMirrorTest` pattern — a drift would make an honest alert born paused).
- [ ] **AC-4 (`droppedFrom()`, the one definition of dormant)** — the kept array is Search's
      surviving query, **plus** an `f` key with `[]` for an attribute Search still offers but whose
      every stored value it dropped (the `keptOf()` contract, plan D4). With `$c` = Q0's criteria:
      `$c->droppedFrom($c->toQuery())` is `[]`; so is `droppedFrom()` of the same parameters with keys
      and values in another order and upper-case hex (order-insensitive). Kept with `Brand: []` →
      `[option Fender]`; for a criteria with Brand: Fender **and** Squier, kept with Squier only →
      `[option Fender]`; kept **without** the Brand key → `[attribute Brand]` (no option entries); kept
      without the Strings range → `[attribute Strings]`; without `price` → `[price EUR]`; without `q` →
      `[text]`; kept `[]` for a criteria with a category (category unknown) → exactly `[category]`.
      Result order: category, then attributes/options in canonical order, price, text. A dropped
      `yes`/`no` is reported as its attribute. `droppedFrom()` never throws on an empty or partial
      kept array (N-3 binds `fromQuery()` only).

### Aggregate (Domain unit)

- [ ] **AC-5 (subscribe)** — `SearchAlert::subscribe($id, $ann, $criteria, held: 0, sameHeld: false,
      $now)` returns an alert with those `id()`, `subscriberId()`, `criteria()`, `createdAt()`, and
      `criteriaKey()` = `$criteria->key()`. The class does not use `RecordsEvents`.
- [ ] **AC-6 (N-4 before N-5)** — `sameHeld: true` throws `SearchAlertAlreadyExists` **even with
      `held: 20`**; `held: 19` succeeds; `held: 20` with `sameHeld: false` throws
      `TooManySearchAlerts` (`MAX_ALERTS = 20`).
- [ ] **AC-7 (N-7)** — `assertCancellableBy($ann)` returns for Ann's alert; `assertCancellableBy($bob)`
      throws `NotTheSubscriber` (ids compared by value).

### Subscribing (Feature, DAMA)

- [ ] **AC-8 (slot, anonymous)** — anonymous `GET /browse?<Q0>` → the slot holds exactly one
      `a[data-auth-overlay]`, whose `_target_path` (parsed from the href) equals `<main>`'s
      `data-search-url`; no `form`, no CSRF input; the response sets no session cookie.
- [ ] **AC-9 (slot, signed in)** — as Ann → the slot holds one `form.search-alert-subscribe` (method
      post, action `/alerts`) whose hidden inputs, read back as a query, equal the page's surviving
      query (as sets) and include **no `page`** even on `?…&page=3`; one `_token`; the button text.
      With **no criteria at all** (`GET /browse` on a site with no published listing), the slot is
      empty for both Ann and anonymous. `BrowseUiTest`'s *"Nothing fills the slot yet"* assertion is
      replaced by AC-8/AC-9.
- [ ] **AC-10 (subscribe, and the round trip)** — Ann submits AC-9's form → **303** `/alerts`, flash
      *"We'll email you when a matching listing is published."* Exactly one `notification_search_alert`
      row: `subscriber_id` = Ann, `criteria` = Q0 canonical, `criteria_key` = its key, `created_at` =
      the clock. `/alerts` shows *"Basses · Brand: Fender · Strings: 5–6 strings · Price: up to 800 EUR ·
      “jazz”"* with **no Paused marker**, and its **"View search"** href's parameters equal the slot
      page's `data-search-url` parameters (as sets). A posted `subscriber_id` field is ignored.
- [ ] **AC-11 (intended action)** — anonymous follows AC-8's link and signs in → lands on the Q0 browse
      URL (`IntendedActionRedirectTest` gains the case); no alert row exists until the POST (no GET
      writes, ADR-0015).
- [ ] **AC-12 (N-4, dedupe)** — Ann posts Q0 again, and once more with values reordered, an attribute
      id upper-cased and a value repeated → each **303** `/alerts`, flash *"You already have this
      alert."*; still one row. **Backstop:** two `SearchAlert`s with equal criteria for Ann saved
      directly through `DoctrineSearchAlertRepository::save()` → the second throws
      `SearchAlertAlreadyExists`, one row, and the connection is still usable (a following `SELECT`
      succeeds).
- [ ] **AC-13 (N-5, cap)** — Ann holds 20 alerts; a new search → **422**, the `/alerts` page with
      *"You have 20 search alerts. Cancel one to add another."*; no row. One of her 20 again → AC-12's
      303 (dedupe first).
- [ ] **AC-14 (criteria refused)** — Ann posts, with a valid token, a malformed attribute id, an
      inverted range, a 101-character `q`, and an empty criteria set (only `_token`) → each **422**, the
      `/alerts` page with *"This search can't be saved as an alert."*; no row; **no limiter token
      consumed**.
- [ ] **AC-15 (hostile shapes)** — `f=x`, `r=x`, `price[currency][]=EUR`, `q[]=x`, `category[]=x`
      (each with a valid token and otherwise Q0) → **422** as AC-14, never 400 or 500.
- [ ] **AC-16 (CSRF)** — missing or wrong `_token` → **422**, the `/alerts` page with *"Your session
      expired. Reload the page and try again."*; no row; no limiter token consumed.
- [ ] **AC-17 (rate limit, keyed by id)** — with Ann's `search_alert_subscribe` bucket exhausted
      (through `limiter.search_alert_subscribe`) → **429**, the `/alerts` page with *"You have created a
      lot of alerts in the last hour. Please try again later."*; no row. **Bob, same client IP,
      succeeds.** Config: 10 per 1 hour, `sliding_window`, default pool.
- [ ] **AC-18 (anonymous)** — anonymous `GET /alerts`, `POST /alerts`, `POST /alerts/{id}/cancel` →
      redirect to `/login`; nothing written.

### Listing and cancelling (Feature, DAMA)

- [ ] **AC-19 (list, and its statement budget)** — Ann with three alerts (Q0; one with a boolean; one
      with **no category** and only text) and Bob with one: `GET /alerts` as Ann → 200 with exactly her
      three, newest first, each described, none of Bob's. Statements, the signed-in user refresh
      excluded: **1** (alerts, hydrated in one query) **+ ≤ 2 per alert with a category** (Search's
      `facetSchemaFor()` — 0 for an alert without one) **+ 3** (category outline, attribute labels,
      option labels — once for the whole page, never per alert). Ann's page: ≤ 1 + 2·2 + 3 = **8**.
      With 20 alerts (the N-5 cap): ≤ **44**. None writes.
- [ ] **AC-20 (cancel)** — Ann `POST /alerts/{id}/cancel` with a valid token → **303** `/alerts`,
      flash *"Alert cancelled."*; the row is gone. Bob (valid token via `mintToken()`), an unknown UUID
      and `not-a-uuid` → one identical **404** (normalised); Ann's row intact. A second POST by Ann →
      the same 404. Missing/wrong token → **422** with AC-16's sentence; nothing deleted. `GET
      /alerts/{id}/cancel` → **405**.

### Paused (Feature, DAMA — every schema change through the real Catalog handlers)

- [ ] **AC-21 (archived option → paused; restore → in force)** — archive Brand's *Fender*: Ann's Q0
      alert shows *"Paused — ‘Fender’ is no longer offered"* and keeps its Cancel button; its row is
      **byte-identical** (`criteria`, `criteria_key`). An alert holding Brand: Fender **and** Squier
      shows the same reason. Restore *Fender* → no marker on either.
- [ ] **AC-22 (other causes, one definition)** — each on a fresh alert, no other change:
      - **Brand archived** → *"Paused — ‘Brand’ is no longer a filter here"* (no option reason);
      - **Basses moved under Keys** (Body wood, defined on Guitars, leaves its lineage — nothing was
        archived) → an alert *Basses · Body wood: Alder* shows *"Paused — ‘Body wood’ is no longer a
        filter here"*; moved back → no marker;
      - **an empty category deleted** (an alert on a leaf with no listings and one attribute filter,
        then the admin deletes the attribute and the category) → *"Paused — this category no longer
        exists"* and **no** attribute reason;
      - **an unused option hard-deleted** → *"Paused — a filter that no longer exists is no longer
        offered"*, never a 500;
      - **two drops** — an alert saved through the repository with Brand: Fender and price currency
        `GBP` (well-formed for Notification, not on Search's allow-list — how a removed currency
        looks), then Fender archived → *"Paused — ‘Fender’ is no longer offered; prices in GBP are no
        longer searchable"*;
      - an alert whose stored values were posted in a different order and case than Search returns
        them → **no** marker (order-insensitive);
      - the **no-category text alert** → no marker, and no Search statement for it.
- [ ] **AC-23 (derived, never stored — one definition)** — after AC-21/AC-22,
      `notification_search_alert`'s columns are still exactly `id, subscriber_id, criteria,
      criteria_key, created_at` (`information_schema`); `GET /alerts` issues no write. A scan finds no
      `archived_at`, `catalog_` table name or `parent_id` under `src/Infrastructure/Notification`,
      `src/Domain/Notification`, `src/Application/Notification` or `templates/notification` (paused is
      decided by Search's resolution + `droppedFrom()`, never by a second check); and no Catalog write
      statement during AC-21/AC-22 names `notification_search_alert`.

### Cross-cutting

- [ ] **AC-24 (privacy)** — no page of the flow contains Ann's or Bob's address, or Bob's id on Ann's
      pages. Every refusal in AC-13…AC-18, AC-20 logs nothing at `error` (the framework's 404 record
      excepted, ADR-0013 d.3); `RecordingSentryTransport` stays empty.
- [ ] **AC-25 (context isolation)** — new `NotificationIsolationTest` (copied from
      `CatalogIsolationTest`): nothing under `Domain/Notification` or `Application/Notification`
      references another context (only `App\Domain\Notification`, `App\Application\Notification`,
      `App\Domain\Shared`); `notification_search_alert` is named only under
      `Infrastructure/Notification` (and the migration); each scan asserts it read more than zero
      files. `SearchCriteriaForNotification` lives in `Infrastructure/Search/Integration/`.
      `SearchAlertId` and `SubscriberId` join `UuidIdShapeTest`'s ring. `ListingIsolationTest`,
      `CatalogIsolationTest`, `SearchIsolationTest` green unchanged.
- [ ] **AC-26 (one shape parser, one surviving query)** — `BrowseController` and
      `SearchAlertController` both build their input with `BrowseParameters::fromArray()`; the browse
      page's links and `SearchCriteriaForNotification::keptOf()` both build the surviving query with
      `BrowseParameters::survivingOf()` (a scan: neither file rebuilds `f`/`r`/`price` itself); every
      existing `/browse` test is green unchanged.
- [ ] **AC-27 (tests bite)** — each mutation fails a named test (recorded in the commit message):
      - (a) `AlertCriteria` drops a malformed value instead of refusing → AC-2 / AC-14
      - (b) no sorting in the canonical form → AC-1 / AC-12
      - (c) no de-duplication of values → AC-1 / AC-12
      - (d) ids not lower-cased → AC-1 / AC-12
      - (e) N-5 checked before N-4 → AC-6 / AC-13
      - (f) drop N-5 → AC-6 / AC-13
      - (g) drop N-3 (empty criteria accepted) → AC-2 / AC-14
      - (h) `save()` without `ON CONFLICT` (or the unique index dropped) → AC-12 backstop
      - (i) the limiter keyed by client IP → AC-17 (Bob refused)
      - (j) the limiter consumed before CSRF or criteria parsing → AC-14 / AC-16
      - (k) drop `assertCancellableBy()` in the cancel handler → AC-7 / AC-20
      - (l) the slot renders for empty criteria → AC-9
      - (m) the slot's hidden inputs include `page` → AC-9
      - (n) the subscriber id read from the request body → AC-10
      - (o) the list read without the `subscriber_id` filter → AC-19
      - (p) archiving an option rewrites or deletes alerts → AC-21
      - (q) the cancel route accepts `GET` → AC-20
      - (r) the slot's `_target_path` is `/browse` without the query → AC-8 / AC-11
      - (s) labels read once per alert (N+1) → AC-19 (budget)
      - (t) `droppedFrom()` compares attributes only, ignoring options → AC-4 / AC-21 (Fender + Squier)
      - (u) `droppedFrom()` order- or case-sensitive → AC-4 / AC-22 (no marker)
      - (v) paused decided by a Notification-side `archived_at` check instead of Search's resolution →
        AC-22 (the move case) / AC-23 (scan)
      - (w) `keptOf()` builds the surviving query with its own code → AC-26 (scan)
      - (x) a paused flag persisted (a column, or a write on `GET /alerts`) → AC-23
      - (y) a dropped category reported with its attributes too → AC-4 / AC-22
      - (z) an unknown label throws instead of the fallback wording → AC-22 (hard-delete case)
- [ ] **AC-28** — `make check` green, `make test` passes **twice in a row**, Deptrac 0 violations with
      `--fail-on-uncovered`, `make migration.make` empty after the migration task, CI-mode run
      (`php -d zend.assertions=-1 vendor/bin/phpunit`) green. **Hand-check in Chromium:** on a
      0-result page, the subscribe button posts normally (the `search` controller does not intercept
      it); after a facet change swaps `<main>` the slot form carries the new search; the overlay link
      opens the dialog and returns to the search after sign-in; a paused alert reads clearly on
      `/alerts`.

---

## Failure contract

| Condition | Expected behaviour | Kind |
|---|---|---|
| Malformed criteria (any AC-2 class), hostile shape, or empty criteria | 422, `/alerts` page: *"This search can't be saved as an alert."* Nothing written, no limiter token. | tampering |
| Missing/invalid CSRF token on subscribe or cancel | 422, `/alerts` page: *"Your session expired. Reload the page and try again."* | tampering |
| Same search already held (N-4), incl. a double-click | 303 `/alerts`, flash *"You already have this alert."* (limiter token spent — accepted). Two requests racing past the pre-check → the unique index; the loser gets the same 303. | idempotent |
| 20 alerts held (N-5) | 422, `/alerts`: *"You have 20 search alerts. Cancel one to add another."* Two racing new searches at 19 may both land (21) — accepted, plan D7. | policy |
| Over 10 subscribes in a sliding hour | 429, `/alerts`: *"You have created a lot of alerts in the last hour. Please try again later."* | abuse |
| Anonymous on `/alerts…` | Firewall entry point → `/login`, target stashed (ADR-0015). | authz |
| Cancel of someone else's / unknown / malformed id, or a second cancel | One 404. | authz |
| An option/attribute in an alert archived, hard-deleted, or moved out of the category's lineage; the category deleted; a currency removed from Search's allow-list | The alert row is unchanged; `/alerts` shows it **Paused** with the reason; slice 14 will match it to nothing. Restore/undo un-pauses it; a hard delete keeps it paused for good (the member can cancel it). | by design (N-8) |
| A stale `/browse` page (schema changed after render) subscribed | The alert stores what the page showed and may be born paused — `/alerts` says so right away. | race |
| Browse URL longer than 2048 bytes (overlay target) | `IntendedActionPath` refuses it; after sign-in the member lands on the default page and searches again. Accepted. | edge |
| A Search read fails while listing alerts (DB error) | The usual 500, logged at `error` → Sentry. No partial page with guessed markers. | dependency |
| Subscriber's account later deleted (future) | Rows orphaned (no FK, ADR-0009); on the erasure list; slice 14's delivery skips a missing account. | deferred |
| Deploy window: code before migration | `/alerts` and the POSTs 500 until `migrate`; `/browse` and the slot do not read the table. | deploy |
| Redis down | Sessions and the limiter fail → the usual 500. | dependency |

---

## Open questions for the owner

Decided 2026-12-03 and no longer open: **dormant, not pruned**; **the unsubscribe token goes to slice
14**; **a derived "Paused" marker on `/alerts`**. Each remaining question has a recommended default;
the plan is written to the default.

- **Q1 — At most 20 alerts per member?** **Recommend: yes** (`SearchAlert::MAX_ALERTS`, a Domain
  constant like ADR-0011's caps). Generous for a person; bounds slice 14's work per publish **and**
  `/alerts`' statement count (AC-19: ≤ 44).
- **Q2 — Rate limit: 10 new alerts per member per hour?** **Recommend: yes** (Constitution §8). Keyed
  by user id, after CSRF and criteria parsing (ADR-0030's order).
- **Q3 — Cancel = delete the row, or a `cancelled_at` state?** **Recommend: delete** (plan D6).
  Nothing reads a cancelled alert; a state would add an "active" predicate that slice 14 and the cap
  must both remember (the copies-of-"live" lesson, ADR-0031). Deletion is also the GDPR answer.
- **Q4 — Paused reasons: one line naming every dropped item, or only the first?** **Recommend: every
  item, joined with `; `** (a category drop alone excepted). A member fixing a paused alert by
  re-subscribing wants the whole list; there are at most a handful.
- **Q5 — Should a paused alert link to a "fixed" search?** **Recommend: no** — its "View search"
  link already opens `/browse` with the criteria, where Search shows what survives; the member can
  subscribe to that and cancel the paused one. One less route.
- **Q6 — Show the slot only on 0-result pages?** **Recommend: yes** (roadmap, PRD "otherwise empty
  database"). Widening it later is one template line.
- **Q7 — A confirmation mail on subscribe?** **Recommend: no.** The member is signed in and verified,
  the flash confirms, and every extra mail costs relay reputation (PRD §9).
- **Q8 — Do alerts expire?** **Recommend: not now.** Revisit with slice 14's deliverability numbers.
- **Q9 — Include the free-text `q` in alert criteria?** **Recommend: yes** — it is part of the search
  the member saw. Whether slice 14 lets the trigram fallback (S-18) answer an alert is slice 14's
  call (lean: exact only — a fuzzy mail is a wrong mail).
- **Q10 — Paths and wording:** `/alerts`, `/alerts/{id}/cancel`, the button *"Email me when a match
  is listed"*, the Paused reasons above, the `/profile` link. **Recommend: as written.**

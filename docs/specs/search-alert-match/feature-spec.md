# Feature Spec: search-alert-match

> The *what & why*. Disposable: it dies once the feature ships and its behaviour lives in tests +
> code. Make it **executable** (measurable, enumerated), not pretty. Must not contradict the
> [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `search-alert-match`, Phase 2 item **14 of 15**, the second and last slice of
  "Subscribe to this Search" (item 13, `search-alert-subscribe`, made the alerts; this one makes them
  fire). Item 15 (`phase2-gate`) sends this slice's mail to real inboxes.
- **Bounded context(s):**
  - **`Notification`** — the owner. Its first use case driven by another context's event, its first
    Messenger message, its first mail (delivered through an Identity-side adapter), its second door to
    N-7 (the unsubscribe link), and a second table, `notification_alert_notice` (the "already told"
    ledger, N-11). New local ids `ListingId`, `SellerId` (ADR-0019 local copies).
  - **`Search`** — one new port method, `SearchPort::hit()`, and one new rule, **S-20** (one listing
    against one query: the one fragment, exact text only). The adapter `SearchCriteriaForNotification`
    gains `matching()`. Still writes nothing (ADR-0023).
  - **`Identity`** — one adapter, `Infrastructure/Identity/Integration/SubscribersForNotification`, the
    only place the subscriber's address exists (ADR-0030's "a port that delivers").
  - **`Listing`** — **no code change**; `ListingPublished`'s docblock loses "accepted while nothing
    listens" and gains the reason it is still accepted (plan D2).
- **Related PRD items:** US-5 (*"automatically notified the moment a matching instrument is
  published"*), FR-6 (*"evaluating new listing inputs against active alert parameters and firing an
  immediate matching email notification upon a successful lookup hit"*), §9 IP reputation (external
  relay, one-click unsubscribe for the spam gate), Constitution §8 (email isolation).
- **Governing ADRs:** ADR-0008 (events recorded on the aggregate), **ADR-0010** (sync dispatch, async
  mail, the outbox trigger — *"revisit when an event has a consequence the user cannot compensate for
  (a payment, a search alert)"* — **amended**), ADR-0011 / ADR-0015 (mail scanners prefetch links; no
  GET changes state), **ADR-0019** (own words, local ids, adapter with the owner — **amended**),
  **ADR-0021 d.5** (dispatch after commit; *"a crash between commit and dispatch loses the event;
  accepted while nothing listens"* — **amended**), **ADR-0023** (Search is a read-only projection —
  **amended**), ADR-0027 (`ListingPublished` also from create), **ADR-0031** (live predicate — this
  slice adds **no** fifth copy, plan D4 — **amended**), ADR-0032 (claim, then mail, in one
  transaction — reused), **ADR-0033** (Notification, `AlertCriteria`, `keptOf`/`droppedFrom`, N-7 —
  **amended**), ADR-0009 (erasure list, `UuidIdShape` ring — **amended**), and **ADR-0034** (new,
  task T0).
- **Status:** **Approved 2026-12-04** — Q1–Q10 all as recommended (outbox declined; one notice per
  member per listing; own listings skipped; publish-events only; exact text; no cap/digest; one-alert
  unsubscribe; wording as written; no re-run command; token in Infrastructure)
- **Date:** 2026-12-04

> **What this slice teaches, beyond the feature.**
>
> 1. **A listener that only enqueues.** `ListingPublished` gets its first listener, and the listener
>    does one thing: puts a `MatchSearchAlerts` message on the `async` queue. Publishing stays as fast
>    as it was (one `INSERT`), and the expensive part — N alerts × a Search resolution — runs in the
>    worker, with Messenger's retries.
> 2. **The outbox trigger fired on its own named example, and was declined again — for a reason, not
>    by habit.** ADR-0010 said "revisit for a search alert". The window between commit and dispatch is
>    in-process with no I/O in it; a lost alert costs a member one notice about a listing that is still
>    on `/browse` for them to find. That is different from a lost payment. Written down, with what
>    would change the answer.
> 3. **One definition of "matches".** Search's `PostgresSearch::matching()` fragment already holds
>    every predicate — published, **live**, subtree, facets, ranges, price, text. Matching one listing
>    is that fragment plus `AND l.id = :listing`. No PHP re-implementation, and — because the fragment
>    is reused — **no fifth copy of "live"** (ADR-0031 counted four).
> 4. **Dormant matches nothing, decided by the one definition.** A paused alert is skipped by
>    `droppedFrom(keptOf())` before Search is asked whether it matches; the broader surviving query is
>    never executed for it.
> 5. **A claim is not an aggregate.** "Tell a member about a listing at most once" is a unique key on a
>    ledger row, written by `INSERT … ON CONFLICT DO NOTHING` — the claim, then the mail, in one
>    transaction (ADR-0032's third answer to ADR-0009's ordering rule, reused).
> 6. **A token that must not be a challenge.** The unsubscribe link is the inverse of the reset link
>    (ADR-0011): it must work repeatedly, be printed in every mail and never be revocable on its own —
>    so it is **derived** (an HMAC of the alert id), never stored, and lives in Infrastructure as a
>    signature, like CSRF, not in the Domain as a challenge.

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Match** | A published, **live** listing that satisfies an alert's criteria **as Search resolves them today**, by Search's one matching fragment, with the **exact** text match only (S-20). Evaluated once, when the listing becomes public. | Similar (trigram) text matches (S-18) — never a match for an alert; a listing that *would* match a dormant alert's surviving query |
| **Hit** (`SearchPort::hit()`) | Search's answer to "is this one listing in this query's result set, and what does a results page show for it?" — a `ListingHit` or `null`. One statement. | `search()` (a page with counts) |
| **Matched listing** (`MatchedListing`) | Notification's copy of a hit: id, title, price, currency. What the mail shows. **No seller field exists to fill.** | the `Listing` aggregate |
| **Notice** | One alert mail to one member about one listing. **At most one per member per listing, ever** (N-11) — however many of their alerts match, and however often the listing is re-published. | a digest (non-goal); the `SendEmailMessage` |
| **Notice ledger** (`notification_alert_notice`) | Rows `(subscriber_id, listing_id, noticed_at)`, PK on the first two: the claim that makes N-11 true. Written only by `AlertNotices::once()`. | an aggregate (it has no behaviour) |
| **Own listing** | A listing whose seller is the alert's subscriber. Never noticed (N-10). | — |
| **Unsubscribe link** | `/unsubscribe/alert/{id}/{token}`, `token` = HMAC-SHA256 of the alert id under `kernel.secret`, domain-separated. Derived, never stored. **GET** shows one button and changes nothing; **POST** deletes the alert (N-7's second door), CSRF-free, idempotent, 200. | `/alerts/{id}/cancel` (signed-in, CSRF, 303) |
| **One-click** | RFC 8058: the mail's `List-Unsubscribe: <https://…>` + `List-Unsubscribe-Post: List-Unsubscribe=One-Click`, which lets the mailbox provider POST the link for the member. | a link that unsubscribes on GET (forbidden — scanners prefetch) |

## User story

As a **gear buyer with a search alert**, I want **one email when a listing matching my search is
published** — with a one-click way to stop it — so that **I hear about rare gear the moment it
appears, without checking the site, and without being spammed.**

## In scope

- The first listener on `ListingPublished` (`MatchAlertsOnListingPublished`, Infrastructure/
  Notification): enqueues one `MatchSearchAlerts(listingId, sellerId)` on `async`; catches and logs
  every failure; never fails the publish.
- `MatchSearchAlertsHandler` (Application/Notification, a Messenger handler): for each alert —
  own listing? (N-10) → dormant? (N-8/N-9) → `SearchCriteria::matching()` → `AlertNotices::once()`
  claims and, in the same transaction, `Subscribers::tell()` queues the mail.
- `SearchPort::hit(FacetedQuery, string $listingId): ?ListingHit` (S-20) in `PostgresSearch`, built
  on `matching()` with `TextMatch::Exact`.
- `SearchCriteria::matching(AlertCriteria, ListingId): ?MatchedListing` in
  `SearchCriteriaForNotification`, through the **same** resolution path as `keptOf()`.
- The alert mail (text + HTML) via `SubscribersForNotification` (Identity), with `List-Unsubscribe`
  and `List-Unsubscribe-Post` headers and a visible unsubscribe link.
- `GET`/`POST /unsubscribe/alert/{id}/{token}` + `UnsubscribeFromSearchAlert` command and handler.
- The `notification_alert_notice` table (hand-written migration, `schema_filter`, a shape test).
- `messenger.yaml` routing (`async` in prod, `sync` in test).
- Docs: ADR-0034 + amendments, CLAUDE.md, infrastructure.md (`APP_SECRET` rotation line, erasure
  list), roadmap, FORboehpyk.md.

## Non-goals (explicit, hold the line)

- **No outbox, no repair sweep, no operator re-run command** (Q1, Q9). The commit → dispatch window
  stays open, documented.
- **No re-fire on renew, on edits of a published listing, or on a price drop** (Q4). Only "became
  public" (`ListingPublished`) is evaluated — including publish-again after withdraw, de-duplicated by
  N-11.
- **No retroactive matching**: an alert created after a listing was published is not told about it.
- **No similar (trigram) text matches** (Q5, S-20).
- **No digest, no per-member mail throttle, no quiet hours** (Q6). Volume is bounded by N-5 (≤ 20
  alerts) and N-11 (one notice per member per listing).
- **No "unsubscribe from everything"**, no `mailto:` `List-Unsubscribe`, no bounce/complaint handling
  (Q7).
- **No change to `/alerts`** (no "last notified", no notice history).
- **No category pre-filter, no keyset paging of alerts** (`ponytail:` — plan D8).
- **No pruning of the notice ledger** (`ponytail:` — plan D6).
- **No deliverability proof** — SPF/DKIM/DMARC and real inboxes are item 15's gate.
- **No change to `Listing`'s code, to Search's `/browse`, or to `ListingPublished`'s payload.**

## Acceptance criteria (the Definition of Done checklist)

### Search — one listing, one query (S-20)

- [ ] **AC-1** — `SearchPort::hit($query, $listingId)` returns the listing's `ListingHit` (id, title,
      price, currency, published-at — the same values `search()` would show) **iff** the listing
      satisfies `PostgresSearch::matching()` for `$query` with `TextMatch::Exact`. `null` for, each
      with its own fixture row: a draft; a withdrawn listing; a published listing with `expires_at` one
      second before the Clock's now (and a hit **at** the expiry second — both sides of S-19's
      boundary); a listing outside the category's subtree; one failing a choice selection, a boolean
      selection, a range bound, the price currency, a price bound; one whose text matches only by
      trigram (`title_folded %> …`) and not by `document @@ search_tsquery(:q)` — **even though**
      `search()` would answer that query by the similar match. A listing satisfying every predicate in
      a subtree descendant is a hit. **Exactly one statement**; `now` read once from `Clock`.
- [ ] **AC-2** — `hit()` builds its SQL by calling `matching()` and appending only `AND l.id =
      :listing` (and its select list). A scan of `PostgresSearch.php` (comments stripped) finds
      `expires_at >= :now` **exactly once** and `l.status = 'published'` **exactly once**: the
      predicate count of ADR-0031 does not grow. `SearchIsolationTest`'s existing scans (no
      `seller_id`, no select-star, no write keyword) pass over the new method.

### Notification — the decision (Domain, no kernel)

- [ ] **AC-3** — `ListingId` and `SellerId` (Notification) are `UuidIdShape` ids with their own
      exceptions, in `UuidIdShapeTest`'s ring (a cross-type `equals()` is a `TypeError`).
- [ ] **AC-4** — **N-10:** `SearchAlert::isOwnListing(SellerId)` is `true` iff the seller id's value
      equals the subscriber id's value (compared by string — two roles, two types, L-22's precedent);
      case-variant input is canonicalised by the id VOs first.
- [ ] **AC-5** — `MatchSearchAlertsHandler`, with recording doubles for every port (unit, no kernel):
      for an own-listing alert it calls **neither** `keptOf()` nor `matching()`; for a dormant alert
      (`droppedFrom(keptOf())` non-empty) it calls `keptOf()` and **not** `matching()`; for an active
      alert whose `matching()` is `null` it never calls `AlertNotices::once()`; for a hit it calls
      `once()` with (subscriber, listing, the Clock's now) and `Subscribers::tell(alert, hit)` only
      **inside** `once()`'s callable. Order per alert: N-10 → N-8 → match → claim.
- [ ] **AC-6** — **Failure isolation:** when `tell()` (or `matching()`) throws for alert 2 of 3,
      alerts 1 and 3 are still processed (3 is told), and **after** the loop the handler throws one
      `AlertsNotNotified` whose message names the listing id and the failed alert id only (no
      address, no criteria), `previous` = the original exception — so Messenger retries the message
      and, once exhausted, logs it at `critical` (→ Sentry).

### Notification — end to end (functional, DAMA, `ClearsRateLimiters`)

- [ ] **AC-7** — **What fires.** With an alert matching listing L (Ann's alert, Bob's listing), exactly
      **one** mail reaches Ann after each of: "Save and publish" on `/sell` (create, ADR-0027);
      "Save and publish" on the edit page (revise); "Publish". **No mail** after: saving a draft;
      revising an already-published listing (title, price into Ann's range); renew (ADR-0031: no
      event); a no-op publish of a published listing.
- [ ] **AC-8** — **What matches.** Alerts on: the listing's category; an ancestor category; a sibling
      category; no category with a text `q`; a choice facet (matching / not matching option); a range
      (inside / outside); price in the listing's currency (inside / outside) and in another currency.
      Mail goes exactly to the subscribers of the matching ones. Every expectation is also asserted
      against `/browse` with the same criteria (the listing is on the page ⇔ the alert was mailed),
      so "matches" cannot drift from what the member saw.
- [ ] **AC-9** — **Dormant matches nothing.** Alert *Brand = Fender ∧ Finish = Red*; Finish's option
      Red archived; listing *Fender, Blue* published → **no mail** (its surviving query, *Brand =
      Fender*, would match). Same with the category moved out of the attribute's lineage. After
      `restore`, a second matching listing → mailed.
- [ ] **AC-10** — **Own listing (N-10).** Ann's alert matches Ann's own published listing → no mail,
      and the recorded statements for that alert are **zero**.
- [ ] **AC-11** — **Live at match time.** The listing is withdrawn — or the `MovableClock` passes its
      `expires_at` — between publish and the handler run (the message dispatched by hand) → no mail,
      no notice row.
- [ ] **AC-12** — **N-11, one notice per member per listing.** (i) Ann holds two alerts both matching L
      → **one** mail. (ii) The handler run twice for the same message (a retry) → still one mail, one
      ledger row. (iii) L withdrawn and published again → Ann gets nothing new; Carol, who subscribed
      between the two publishes, gets **one**. (iv) Two different members → one mail each.
- [ ] **AC-13** — **Claim, then mail, one transaction.** With `Subscribers` swapped for a throwing
      double for Ann: no `notification_alert_notice` row for (Ann, L) exists afterwards, and a second
      run with the real adapter mails Ann once. With the real adapter: a ledger row exists **iff** a
      mail was queued.
- [ ] **AC-14** — **The listener only enqueues.** Unit test with a recording `MessageBusInterface`:
      `ListingPublished` → exactly one `MatchSearchAlerts` with the event's listing and seller ids, no
      port or repository touched. With a throwing bus: the listener catches, logs one `error` with
      `listing_id` and `seller_id`, returns normally; functionally, the publish POST is still a 303
      and the listing is published.
- [ ] **AC-15** — **Routing.** `config/packages/messenger.yaml` routes `MatchSearchAlerts` to
      `async` (all envs) and to `sync` under `when@test` only (a config test parsing the YAML,
      `DefaultScheduleTest`'s style). The handler is registered for that message on the default bus.
- [ ] **AC-16** — **Statement budget of one run** (`QueryRecordingStatement`, the `identity_user`
      refresh does not apply — no request): `1` (load alerts) + per alert: own **0**; dormant **≤ 2**;
      active, no hit **≤ 5**; hit **≤ 5 + 3** (claim `INSERT`, the subscriber read, the mail enqueue
      — the last is the `sync` send in test). A fixture of 1 own, 1 dormant, 2 non-matching and 2
      matching alerts stays within the sum.

### The mail

- [ ] **AC-17** — **Content and privacy.** `To:` the subscriber's address only; no `Reply-To`, `Cc`,
      `Bcc`; subject contains the listing title. Text and HTML parts contain: the title, the price
      with its currency, an absolute link to `/listings/{id}`, an absolute link to the alert's search
      (`/browse?` + `criteria.toQuery()`), a link to `/alerts`, and the unsubscribe link. Neither part
      nor any header contains the seller's email, phone, Telegram handle or `seller_id`. All URLs are
      absolute on `DEFAULT_URI`'s host (the worker has no request).
- [ ] **AC-18** — **One-click headers.** `List-Unsubscribe: <https://…/unsubscribe/alert/{id}/{token}>`
      (angle brackets, absolute, the same URL as the body link) and `List-Unsubscribe-Post:
      List-Unsubscribe=One-Click`, exactly.

### Unsubscribe

- [ ] **AC-19** — **Token.** `UnsubscribeLinks::tokenFor($id)` is base64url without padding, 43
      characters, = HMAC-SHA256 under `kernel.secret` of `"notification.search_alert.unsubscribe:" .
      $id`, pinned to a literal for a fixed id and secret; differs per alert and per secret;
      `isValid()` uses `hash_equals` (source scan). No column holds it (`information_schema` over
      `notification_%`), and no log record during a match run or an unsubscribe contains it.
- [ ] **AC-20** — **GET changes nothing.** `GET` with a valid link → 200, a page with exactly one form
      (`method=post`, `action` = the same path, no `_token`), the alert row unchanged, **zero**
      database statements, `{% block analytics %}` empty, `<meta name="robots" content="noindex">`,
      `<meta name="referrer" content="no-referrer">`. Works anonymous and signed in as anyone.
- [ ] **AC-21** — **POST unsubscribes.** `POST` with a valid link, **no cookie and no CSRF token** →
      200, the alert row gone (exactly one `DELETE`). A second POST → 200, nothing else changes.
      Signed in as a different member → same 200, same deletion (the link is the proof). A
      subsequent matching publish mails nothing for that alert. The member's other alerts untouched.
- [ ] **AC-22** — **One 404.** Wrong token, another alert's token, a truncated token, a malformed id,
      an upper-cased id with the lower-case token → 404 for GET **and** POST, the same body
      (normalised like `SellTest`), nothing deleted, no statement issued.
- [ ] **AC-23** — The routes live outside `^/alerts(/|$)` (no login redirect), have no route
      `requirements`, and `GET`/`POST` are the only methods (others 405).

### Shape, isolation, docs

- [ ] **AC-24** — `notification_alert_notice`: `subscriber_id uuid NOT NULL`, `listing_id uuid NOT
      NULL`, `noticed_at timestamptz NOT NULL`, `PRIMARY KEY (subscriber_id, listing_id)`, no FK, no
      other column (an `information_schema`/`pg_constraint` test — its only shape guard: the table is
      unmapped and in `schema_filter`). `make migration.make` stays empty.
- [ ] **AC-25** — `NotificationIsolationTest` passes unchanged in scope: `Domain/Notification` and
      `Application/Notification` import only Notification and `Shared`. `ListingIsolationTest`'s table
      scans still admit only `Infrastructure/Search` — no Notification or Identity code reads
      `listing_` tables. Nothing under `Domain|Application|Infrastructure/Notification` reads
      `identity_user`.
- [ ] **AC-26 (tests bite)** — each mutation fails a named test (recorded in the commit message):
      - (a) `hit()` falls back to the similar match (or uses `search()`'s S-18 decision) → AC-1
      - (b) `hit()` writes its own `WHERE` instead of `matching()`, dropping the live predicate → AC-1 / AC-2
      - (c) the handler skips the dormant check (matches on the surviving query) → AC-5 / AC-9
      - (d) N-10 dropped → AC-4 / AC-10
      - (e) N-10 checked after Search → AC-5 / AC-10 (budget)
      - (f) the ledger keyed per alert, not per member → AC-12 (i)
      - (g) mail outside `once()`'s transaction (or before the claim) → AC-5 / AC-13
      - (h) the claim without `ON CONFLICT DO NOTHING` → AC-12 (ii)
      - (i) one failing alert aborts the loop → AC-6
      - (j) failures swallowed with no final throw → AC-6
      - (k) `MatchSearchAlerts` routed to `sync` outside test → AC-15
      - (l) the listener rethrows → AC-14
      - (m) the GET unsubscribes → AC-20
      - (n) the token without the domain-separation prefix → AC-19
      - (o) token compared with `===` → AC-19 (scan)
      - (p) unsubscribe under `^/alerts` or behind CSRF → AC-21
      - (q) a `Reply-To` added → AC-17
      - (r) `List-Unsubscribe-Post` missing, or a relative `List-Unsubscribe` → AC-18
      - (s) renew records `ListingPublished` → AC-7
      - (t) a re-publish re-mails a member already told → AC-12 (iii)
      - (u) the handler loads a matching hit for an own/dormant alert anyway (budget) → AC-16
      - (v) GET and POST 404 bodies differ, or a forged token issues a statement → AC-22
      - (w) `matching()` resolves the criteria with code of its own instead of `keptOf()`'s path → AC-8 (`/browse` parity) / plan D3 scan
- [ ] **AC-27** — `make check` green, `make test` passes **twice in a row**, Deptrac 0 violations with
      `--fail-on-uncovered`, CI-mode run (`php -d zend.assertions=-1 vendor/bin/phpunit`) green.
      **Hand-check on the dev stack with the real worker** (async routing): publish a matching
      listing → the mail arrives in Mailpit within seconds of the worker's poll, its raw headers show
      both `List-Unsubscribe` lines; open the link → the button page, the alert still on `/alerts`;
      press it → gone; `curl -X POST` the same link with no cookie → 200; stop `messenger-worker`,
      publish → `jobs.messenger.due` > 0, start it → the mail arrives.

## Failure contract

| Condition | Expected behaviour | Kind |
|---|---|---|
| Process dies between the publish's commit and the listener's enqueue | The match never runs; no member is told about that listing. The listing is still on `/browse`. **Accepted** (plan D2, ADR-0010/0021 amendments). | accepted loss |
| The enqueue fails (DB gone right after commit) | Listener catches; one `error` (`listing_id`, `seller_id`) → Sentry; the publish still answers 303. No compensating action (Q9). | accepted loss, signalled |
| `messenger-worker` stopped | Matches queue up in `messenger_messages`; `jobs.messenger.stale` after 600 s (ADR-0010 2026-11-29); they run when it starts. | delay |
| One alert's match or mail throws (DB blip, template, missing account) | That alert's claim rolls back; the others proceed; the message then throws `AlertsNotNotified` (ids only) → Messenger retries (`warning`; claimed members are skipped), then `failed` + `critical` → Sentry. | retry |
| The same message handled twice (retry, redelivery after a killed worker) | N-11: nobody gets a second mail. | idempotent |
| SMTP relay refuses the mail (in the worker, later) | The `SendEmailMessage` retries, then `failed`; the ledger row stays (the notice was claimed and queued). Visible only in `messenger:failed:show`. | ADR-0010 window (iii) |
| The listing is withdrawn or expires before the worker runs | `hit()` is `null` (live predicate) → no mail, no ledger row. | by design |
| The alert is dormant | Skipped before matching (N-9). Restoring the option or undoing the move wakes it for **later** publishes. | by design |
| The alert is deleted (cancel/unsubscribe) after the run loaded it | Race: one mail may still go. Accepted. | race |
| The subscriber's account no longer exists | `tell()` throws (ids only) → that alert fails (row above). Unreachable today — nothing deletes users. | deferred (erasure) |
| Unsubscribe link forged, truncated, wrong alert, malformed id | One 404, GET and POST alike, no statement. | tampering |
| Unsubscribe POST for an alert already gone | 200, same page. | idempotent |
| `APP_SECRET` rotated | Every unsubscribe link already mailed 404s; members can still cancel on `/alerts`. Runbook line. | ops |
| Mail scanner prefetches the link (GET) | Button page, nothing changes. | by design (ADR-0011/0015) |
| Code deployed before the migration | Every matching run fails on the missing ledger table → retries → `failed`; publishing itself is unaffected (the listener only enqueues). Migrate before or with the code. | deploy |

---

## Open questions for the owner

**Decided 2026-12-04: every question below takes its recommendation.**

- **Q1 — The outbox trigger (ADR-0010, ADR-0021 d.5).** The listener is the event's first consumer, and
  ADR-0010 named "a search alert" as the case to revisit. **Recommend: (A) decline the outbox again**
  — the listener only enqueues, after commit; the loss window is in-process (commit → dispatch, no
  I/O between), an enqueue failure is logged to Sentry, and a lost notice costs a member one email
  about a listing they can still find on `/browse`. Everything after the enqueue is durable (Messenger
  retries, `failed`). Alternatives: **(B)** dispatch `ListingPublished` *inside* `holdSteady()` for
  this one listener (the enqueue would commit with the publish, since `async` is
  `doctrine://default`) — closes the window for free but makes d.5 two rules, and any future listener
  that is not enqueue-only would act on a rollback; **(C)** a real outbox table + relay — a process
  and its monitoring for a window that has never been observed. *What would change the answer:* a
  paid alert tier (Billing) — then a promise has money behind it.
- **Q2 — One notice per member per listing, or per alert per listing?** **Recommend: per member**
  (N-11): a member with two overlapping alerts gets one mail, and the same ledger makes re-publish
  silent for anyone already told. The mail's unsubscribe link is the first matching alert's.
- **Q3 — Never mail a member about their own listing?** **Recommend: yes** (N-10). It is noise, and a
  seller testing their own alert sees the listing on `/browse` anyway.
- **Q4 — What fires?** **Recommend:** `ListingPublished` only — create-and-publish, revise-and-publish,
  publish, and **publish-again after withdraw** (re-evaluated; N-11 silences anyone already told).
  **Not** renew (nothing new became public, ADR-0031 records no event), **not** edits of a published
  listing (a price drop is a different feature, "price alerts").
- **Q5 — Text alerts: exact match only?** **Recommend: yes** (S-20). The page falls back to trigram
  only when it would otherwise be empty; for one listing that would mean "fuzzy-match every
  non-match" — a wrong mail is worse than a missed one.
- **Q6 — A per-member mail cap or a daily digest?** **Recommend: neither now.** N-5 (≤ 20 alerts) and
  N-11 bound the volume to "one mail per new matching listing". Revisit with item 15's deliverability
  numbers.
- **Q7 — Unsubscribe scope:** **Recommend: the one alert** the mail came from (RFC 8058 "this list").
  No "all alerts", no `mailto:`.
- **Q8 — Mail wording.** Subject *"New on muzbar: “{title}”"*; body: title, price, *"View the
  listing"*, *"See your search"*, *"Manage your alerts"*, and *"Stop these emails"* (the unsubscribe
  link). No image, no seller name. **Recommend: as written.**
- **Q9 — An operator command to re-run a match by hand** (`muzbar:notification:match-alerts
  <listing-id> <seller-id>`) as the compensating action for Q1's window? **Recommend: no** — the
  window has never fired; the `error` line names both ids. `ponytail:` at the listener names the
  command as the upgrade.
- **Q10 — The unsubscribe token as an Infrastructure signature, not a Domain port?** **Recommend:
  yes** (plan D10). It has no lifecycle, no state and no rule beyond "the HMAC verifies" — CSRF's
  kind of thing. The Domain's rule (N-7: who may delete) gains the link holder as a second door,
  stated in the aggregate's docblock.

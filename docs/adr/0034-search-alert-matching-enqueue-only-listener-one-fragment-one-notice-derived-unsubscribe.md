# ADR-0034: Search-alert matching — an enqueue-only listener, Search's one fragment for one listing, one notice per member per listing, a derived unsubscribe link

- **Status:** Accepted
- **Date:** 2026-12-04
- **Established by** the `search-alert-match` slice ([spec](../specs/search-alert-match/feature-spec.md)
  Q1–Q10; [plan](../specs/search-alert-match/technical-plan.md) D1–D12; owner approved every
  recommendation, 2026-12-04) — Phase 2 item 14.
- **Amends** ADR-0007, ADR-0009, ADR-0010, ADR-0019, ADR-0021, ADR-0023, ADR-0031 and ADR-0033 — see
  the dated 2026-12-04 amendments at the foot of each. **Constitution: no change.**

## Context

ADR-0033 made alerts; nothing fires them. PRD US-5 / FR-6: *"notified the moment a matching
instrument is published"*. Forces:

- `ListingPublished` exists (ADR-0021) and is dispatched **after** `holdSteady()` commits — with
  *"a crash between commit and dispatch loses the event; accepted while nothing listens"*. This is
  its first listener.
- ADR-0010 named this exact case as the outbox's trigger: *"revisit when an event has a consequence
  the user cannot compensate for (a payment, a search alert)."*
- `PostgresSearch::matching()` is the one definition of "a listing is in a result set" — status,
  **live** (S-19), subtree, facets, ranges, price, text. ADR-0031 counted four copies of "live" and
  asked every new public reader to add one.
- A dormant alert must match nothing (N-8) — never its broader surviving query.
- Mailbox providers want one-click unsubscribe (RFC 8058); mail scanners prefetch every link
  (ADR-0011/0015), so no GET may change state.

## Decision

1. **The listener only enqueues (D1).** `Infrastructure/Notification/EventListener/
   MatchAlertsOnListingPublished` dispatches one `MatchSearchAlerts(listingId, sellerId)` on the
   default bus, routed to `async`; it reads nothing, catches every throwable and logs `error` with
   both ids. A publish costs one more `INSERT`, whatever the number of alerts. Notification's Domain
   and Application never see `ListingPublished` — the listener translates Listing's event into
   Notification's command.
2. **The outbox trigger fired on its own example and is declined again (D2, Q1 option A).** The
   commit → enqueue window is in-process with no I/O but the enqueue itself; an enqueue failure is an
   `error` → Sentry; everything after the enqueue is durable (Messenger retries, `failed`); and a lost
   notice is compensable by the member — the listing is on `/browse` under the very search the alert
   saved. No money rides on it.
3. **One definition of "matches" (D3, S-20).** `SearchPort::hit(FacetedQuery, string $listingId):
   ?ListingHit` is `matching()` with `TextMatch::Exact` plus `AND l.id = :listing` — one statement.
   **S-20:** *one listing matches a query iff the one fragment holds for it with the exact text match;
   S-18's similar fallback never applies* (a wrong mail is worse than a missed one). Notification asks
   through `SearchCriteria::matching(AlertCriteria, ListingId): ?MatchedListing`, resolved by the
   **same** private path as `keptOf()`. Because the fragment is reused, ADR-0031's count of "live"
   stays at **four**.
4. **Dormant matches nothing (D4, N-9).** `droppedFrom(keptOf())` non-empty → skip, **before**
   `matching()` is called. `matching()`'s contract says: call only for a non-dormant alert.
5. **Never tell a member about their own listing (D5, N-10).** `SearchAlert::isOwnListing(SellerId)`
   compares by value (two roles, two types — L-22's precedent), checked first: it costs no statement.
   The seller id travels in the message, from the event (Search never selects `seller_id`).
6. **One notice per member per listing, ever — a claim, then the mail, in one transaction (D6,
   N-11).** Port `AlertNotices::once(subscriber, listing, at, callable $tell): bool`; adapter
   `DbalAlertNotices`: `INSERT … ON CONFLICT (subscriber_id, listing_id) DO NOTHING`, and `$tell` only
   when `rowCount() === 1`, inside `transactional()`. Atomic with the queued mail only because `async`
   is `doctrine://default` (ADR-0010 2026-12-02 amendment); the order claim → mail keeps the leftover
   benign (one duplicate) if it ever leaves PostgreSQL (ADR-0032 d.6). **A claim is not an
   aggregate**: an unmapped table, `notification_alert_notice`, PK `(subscriber_id, listing_id)`, in
   `schema_filter`, guarded only by a shape test. Per member, not per alert: overlapping alerts and
   re-publish-after-withdraw mail nobody twice.
7. **A port that delivers (D7).** `Subscribers::tell(SearchAlert, MatchedListing)`, adapter
   `Infrastructure/Identity/Integration/SubscribersForNotification` — the only place the address
   exists. `To:` only; no `Reply-To`/`Cc`/`Bcc`; `List-Unsubscribe: <absolute URL>` and
   `List-Unsubscribe-Post: List-Unsubscribe=One-Click`. `MatchedListing` has no seller field.
8. **The run (D8).** `MatchSearchAlertsHandler` loads every alert (`ponytail:` pre-filter + paging at
   ~10 k), per alert N-10 → N-9 → match → claim, isolates failures, and throws one
   `AlertsNotNotified` (ids only, `previous` = first failure) at the end, so Messenger retries
   (`warning`) and, exhausted, logs `critical` → Sentry. No logger in Application. Registered with a
   `messenger.message_handler` tag in `services.yaml`, so Application imports no Symfony.
9. **Routing (D9).** `MatchSearchAlerts` → `async`; `when@test` → `sync`.
10. **The unsubscribe link is derived, never stored, and is an Infrastructure signature (D10).**
    `token = base64url(HMAC-SHA256(kernel.secret, "notification.search_alert.unsubscribe:" . id))`,
    43 characters, compared with `hash_equals`. The inverse of ADR-0009 d.1 by the same reasoning: a
    challenge must be single-use and revocable; this link must work repeatedly, be printed in every
    mail and die with its alert. N-7 gains a second door: *the holder of its unsubscribe link*.
11. **The routes (D11).** `/unsubscribe/alert/{id}/{token}`, GET and POST, no `requirements`, no
    login, no CSRF (the provider POSTs with no cookie; the 256-bit token is the proof). GET renders
    one button and reads nothing; POST deletes (absent = no-op) and answers 200. One 404 for any bad
    link, no statement.
12. **No new event, no new limiter (D12).**

## Alternatives

- **Match inline in the publish request.** N alerts × ≤ 5 statements on the seller's POST; a Search
  failure becomes the seller's 500. Rejected.
- **(Q1 B) Dispatch `ListingPublished` inside `holdSteady()` for this listener.** Since `async` is
  in PostgreSQL the enqueue would commit with the publish — an outbox for free. Rejected for now: d.5
  becomes two rules, and the next listener that is not enqueue-only would act on rolled-back
  publishes. **The cheapest upgrade** if the window ever matters.
- **(Q1 C) A real outbox table + relay.** A process and its monitoring for a window never observed.
  **Re-opened by** a paid alert tier (a promise with money behind it), or the listener's `error` line
  ever firing.
- **A PHP predicate for "matches".** A second definition that drifts from `/browse`, and a fifth copy
  of "live". Rejected.
- **The similar (trigram) match for text alerts.** Fuzzy-matching every non-match. Rejected (Q5).
- **One notice per alert per listing.** Two overlapping alerts → two identical mails. Rejected (Q2).
- **A `Notice` aggregate.** No behaviour, no transition, no rule beyond the key. Rejected.
- **A stored unsubscribe token** (hashed, ADR-0009 style) cannot be re-printed; a plain one is a
  capability in every dump. **A Domain port for the token**: no state, no lifecycle — CSRF's kind.
- **An operator re-run command** (`muzbar:notification:match-alerts`, Q9): the compensating action
  for decision 2's window. Deferred; a `ponytail:` at the listener names it.

## Consequences

- **Easy:** publishing stays one `INSERT` slower; "matches" cannot drift from `/browse`; retries are
  safe by N-11; the mail carries one-click unsubscribe from day one.
- **Hard:** every alert is evaluated on every publish (seconds in the worker at 1 000 alerts); the
  schema is resolved twice per live alert (`ponytail:`); match messages share the `async` queue with
  mail, so a stopped worker now delays alerts too.
- **Frozen:** S-20; N-11's key `(subscriber_id, listing_id)`; the unsubscribe URL shape and token
  derivation (changing either kills every mailed link); the `MatchSearchAlerts` class name (renaming
  strands queued messages).
- **Rotating `APP_SECRET`** 404s every mailed unsubscribe link (members can still cancel on `/alerts`).
- **`notification_alert_notice` is on the erasure list**; no FK; no retention (`ponytail:`).
- **Deploy:** migrate before or with the code — without the table every run fails into `failed`
  (publishing is unaffected).

# Task List: search-alert-match

> Ordered, small tasks in DDD canonical order. Each should be reviewable in < 5 minutes and is one
> commit on `feature/search-alert-match`. Run `make check` before each commit. Check off as you go.

**Status:** Approved 2026-12-04 (Q1–Q10 as recommended).

**Rules for the whole slice:**
- **The listener only enqueues** (D1). No read, no port, no match in the request; it catches
  everything and logs ids only.
- **One definition of "matches"**: `PostgresSearch::matching()` + `AND l.id = :listing`, exact text
  only (S-20). No PHP predicate, no second `WHERE`, no new copy of `expires_at >= :now`.
- **Dormant is `droppedFrom(keptOf())`, checked before `matching()`** (N-9). Never call `matching()`
  for a dormant alert.
- **Own listing first** (N-10) — it costs no statement.
- **Claim, then mail, inside `AlertNotices::once()`** (N-11) — `INSERT … ON CONFLICT DO NOTHING`,
  never an EM flush; never mail outside the callable. The call site names ADR-0032 and ADR-0010's
  2026-12-02 amendment (atomic only while `async` is `doctrine://default`).
- **Addresses exist only in `SubscribersForNotification`.** No `Reply-To`. Ids only in exceptions and
  logs.
- **No GET changes state.** The unsubscribe GET reads nothing; only its POST deletes.
- Notification's Domain/Application import only Notification and `Shared` (no `Psr\Log` either).

## Decisions & prerequisites
- [x] **T0:** `/adr` → **ADR-0034** (plan D1–D12, alternatives incl. Q1's options B and C and what
      re-opens them) + dated amendments to ADR-0007, ADR-0009, ADR-0010, ADR-0019, ADR-0021, ADR-0023,
      ADR-0031, ADR-0033 (plan Risk 7). No code.

## Domain
- [x] **T1:** Notification `ListingId`, `SellerId` (`UuidIdShape`) + `InvalidListingId`,
      `InvalidSellerId`; add both to `UuidIdShapeTest`'s ring.
- [x] **T2:** `MatchedListing` VO; `SearchAlert::isOwnListing(SellerId)` (N-10) + docblock N-7's
      second door, N-9, N-10, N-11.
- [x] **T3:** Ports — `SearchCriteria::matching()`, `SearchAlertRepository::all()`, new
      `AlertNotices` (`once()`), new `Subscribers` (`tell()`), each docblock stating its contract
      (plan *Interface boundary*).
- [x] **T4:** Search — `SearchPort::hit()` with S-20 in the docblock.

## Application
- [x] **T5:** `MatchSearchAlerts` + `AlertsNotNotified` + `MatchSearchAlertsHandler` (D8: N-10 → N-9 →
      match → `once()`; per-alert catch; one throw at the end, ids only; the `ponytail:` on `all()`).
- [x] **T6:** `UnsubscribeFromSearchAlert` + handler (`fromString` → `remove()`; docblock: the caller
      verified the link).

## Infrastructure
- [x] **T7:** `PostgresSearch::hit()` on `matching()` with `TextMatch::Exact`, row mapper shared with
      `search()`.
- [x] **T8:** `SearchCriteriaForNotification` — extract private `resolve()`; `keptOf()` unchanged in
      behaviour (its suite green untouched); `matching()` → `hit()` → `MatchedListing`; the D3
      `ponytail:`.
- [x] **T9:** *(committed with T3 — an interface method lands with its adapter so every commit is green; likewise T4 with T7, and `SearchCriteria::matching()` with T8)* `DoctrineSearchAlertRepository::all()`.
- [x] **T10:** Migration `notification_alert_notice` (hand-written) + `schema_filter`;
      `DbalAlertNotices` (transactional, `ON CONFLICT`, `rowCount() === 1`, ADR-0032/ADR-0010 comment,
      retention `ponytail:`); `services.yaml` alias. Migrate dev + test; `make migration.make` empty.
- [x] **T11:** `UnsubscribeLinks` (`tokenFor`, `urlFor`, `isValid` with `hash_equals`,
      `%kernel.secret%`).
- [x] **T12:** `SubscribersForNotification` (Identity Integration) + `email/search_alert_match.
      {txt,html}.twig` + the two `List-Unsubscribe` headers; `services.yaml` alias.
- [x] **T13:** `messenger.yaml` routing (`async`; `when@test` `sync`) + `services.yaml`
      `messenger.message_handler` tag on `MatchSearchAlertsHandler`.
- [ ] **T14:** `MatchAlertsOnListingPublished` listener (D1; the Q9 `ponytail:`);
      `ListingPublished` docblock updated (D2).
- [x] **T15:** *(committed with T11 — the link generator needs its route)* `UnsubscribeController` (GET button page, POST delete, one 404, no CSRF, no
      `requirements`) + `notification/unsubscribe.html.twig` (analytics emptied, noindex,
      no-referrer).

## Tests (qa)
- [ ] **T16:** Domain/unit — `SearchAlertTest` (AC-4), ring (AC-3), `MatchSearchAlertsHandlerTest`
      (AC-5, AC-6), `UnsubscribeLinksTest` (AC-19), `MatchAlertsOnListingPublishedTest` (AC-14).
- [ ] **T17:** `SearchHitTest` (AC-1, AC-2).
- [ ] **T18:** `AlertMatchTest` (AC-7…AC-13, AC-16).
- [ ] **T19:** `AlertMailTest` (AC-17, AC-18).
- [ ] **T20:** `UnsubscribeTest` (AC-20…AC-23).
- [ ] **T21:** `AlertNoticeSchemaTest` (AC-24), `MessengerRoutingTest` (AC-15), isolation scans
      (AC-25).
- [ ] **T22:** Mutations (a)–(w) from AC-26, each run and recorded in the commit message.

## Docs
- [ ] **T23:** `CLAUDE.md` status entry + a footgun block (*the listener only enqueues; S-20 — `hit()`
      is the fragment, exact only, never a second `WHERE`; dormant before `matching()`; own listing
      first; claim then mail inside `once()`, re-read if `async` leaves PostgreSQL; the ledger is
      unmapped — AC-24 is its only guard; renaming `MatchSearchAlerts` strands queued messages; a
      stopped worker now delays alerts; rotating `APP_SECRET` kills every mailed unsubscribe link;
      the unsubscribe GET must stay read-free*); docs/infrastructure.md (erasure list +
      `notification_alert_notice`; `APP_SECRET` rotation; the hand-check of a real alert mail);
      `docs/roadmap.md` item 14 ticked with a one-line summary; `FORboehpyk.md` chapter ("the trigger
      fired and we said no — on purpose"; "one fragment, one listing"; "a claim is not an aggregate";
      "a token that must not be a challenge").

## Verify
- [ ] **T24:** `/verify` → reviewer PASS, AC-1…AC-27 checked, `make test` twice, CI-mode run green,
      the AC-27 hand-checks with the real worker and Mailpit.

## Deferred — not this slice
- An outbox, or dispatching `ListingPublished` inside `holdSteady()` (Q1 options C/B) — when an alert
  carries money (a paid tier) or the `error` line ever fires.
- `muzbar:notification:match-alerts` (Q9) — the compensating command.
- Category pre-filter + keyset paging of alerts; one resolution per alert (D3/D8 `ponytail:`s).
- Notice-ledger retention; digest / per-member throttle; price-drop alerts; unsubscribe-all.
- Deliverability (SPF/DKIM/DMARC, real inboxes) — item 15.

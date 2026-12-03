# Task List: search-alert-subscribe

> Ordered, small tasks in DDD canonical order. Each should be reviewable in < 5 minutes and is one
> commit on `feature/search-alert-subscribe`. Run `make check` before each commit. Check off as you go.

**Status:** **Approved 2026-12-03** (revised after the owner's review: unsubscribe token deferred to
slice 14; derived "Paused" marker added; Q1–Q10 approved as recommended).

**Rules for the whole slice:**
- **Notification imports nothing from another context** (Domain/Application: only
  `App\Domain\Notification`, `App\Application\Notification`, `App\Domain\Shared`). Its need of Search
  is its own port, `SearchCriteria`; the adapter lives in `Infrastructure/Search/Integration`.
- **Refuse, never drop** (D3): `AlertCriteria` throws on malformed input. Comment at the call site
  naming `FilterRequest`'s opposite policy.
- **Criteria are written once and never rewritten** (N-8). No prune, no Catalog guard.
- **Paused is derived on every read and never stored** — `droppedFrom(keptOf(…))` is its one
  definition. Notification never reads `archived_at` or a `catalog_` table itself.
- **No GET writes.** The slot subscribes by POST.
- Subscriber id from the session only. No route `requirements`. Limiter keyed by user id, consumed
  after CSRF and criteria parsing (D12).
- `save()` is `INSERT … ON CONFLICT … DO NOTHING` — never an EM flush (D7).

## Decisions & prerequisites
- [x] **T0:** `/adr` → **ADR-0033** (plan D1–D14, alternatives, Risk 7, the one-line token deferral) +
      dated amendments to ADR-0009, ADR-0012, ADR-0015, ADR-0019, ADR-0022, ADR-0023, ADR-0028. No code.

## Domain — `Notification`
- [x] **T1:** `SearchAlertId`, `SubscriberId` (`UuidIdShape`) + `InvalidSearchAlertId`,
      `InvalidSubscriberId`.
- [x] **T2:** `AlertCriteria` (`fromQuery`, `toQuery`, `key`, `equals`, the three mirrored constants)
      + `InvalidAlertCriteria` (D2, D3, N-2, N-3).
- [x] **T3:** `AlertCriteria::droppedFrom()` (D4, N-8 — order-insensitive, never throws, category
      alone, `f` key with `[]` = options dropped).
- [x] **T4:** `SearchAlert` (`subscribe()` N-4 → N-5, `assertCancellableBy()` N-7, readers, docblock
      N-1…N-8) + `SearchAlertAlreadyExists`, `TooManySearchAlerts`, `NotTheSubscriber`,
      `SearchAlertNotFound`.
- [x] **T5:** Ports `SearchAlertRepository` (incl. `ownedBy`) and `SearchCriteria`.

## Application
- [x] **T6:** `SubscribeToSearch` + handler (D3 comment, D7 `ponytail:`).
- [x] **T7:** `CancelSearchAlert` + handler (D6).
- [x] **T8:** `ListSearchAlerts` + handler (D9; per-alert `keptOf()` + `droppedFrom()`).

## Infrastructure
- [x] **T9:** DBAL types `SearchAlertIdType`, `SubscriberIdType`, `AlertCriteriaType` (extends
      `JsonbType`) + `doctrine.yaml` types and the new `Notification` mapping block;
      `SearchAlert.orm.xml` with the unique constraint.
- [x] **T10:** `DoctrineSearchAlertRepository` (`ON CONFLICT` save, `remove`, `countFor`, `existsFor`,
      `get`, `ownedBy`) + `services.yaml` alias; `make migration.make` → `notification_search_alert`;
      migrate dev + test; a second `make migration.make` is empty.
- [x] **T11:** Refactor: `Infrastructure/Search/Http/BrowseParameters` (`fromArray()` +
      `survivingOf()`) extracted from `BrowseController` (no behaviour change; the browse suite green
      unchanged).
- [x] **T12:** `Infrastructure/Search/Integration/SearchCriteriaForNotification` (parse → schema →
      resolve → `survivingOf()` + the `[]` keys; unknown category → `[]`) + `services.yaml` alias.
- [x] **T13:** `rate_limiter.yaml` `search_alert_subscribe` (10 / 1 hour, sliding, house comment);
      `ClearsRateLimiters` docblock inventory; `security.yaml` `^/alerts(/|$)` line.
- [x] **T14:** `DbalAttributeSchema::attributeLabels()` (archived included; non-UUIDs filtered before
      `IN`; empty input → no statement).
- [x] **T15:** `SearchAlertController` — `GET /alerts` (descriptions, "View search", Paused reasons
      with the fallback wording, Cancel, empty state; labels read once) + `notification/alerts.html.twig`.
- [x] **T16:** `SearchAlertController` — `POST /alerts` (CSRF → `BrowseParameters` → `fromQuery` →
      limiter → handler; 303/422/429) with the root-error re-render.
- [x] **T17:** `SearchAlertController` — `POST /alerts/{id}/cancel` (CSRF, 404, 303 + flash).
- [x] **T18:** `search/_alert_slot.html.twig` (D5: empty → nothing; anonymous → overlay link with the
      browse URL as target; signed in → the hidden-input form, no `page`); `/profile` link to
      `/alerts`; minimal styles incl. `.alert-paused`.

## Tests (qa)
- [x] **T19:** Domain unit — `AlertCriteriaTest` (AC-1, AC-2, AC-4), `AlertCriteriaMirrorTest` (AC-3),
      `SearchAlertTest` (AC-5…AC-7); `UuidIdShapeTest` ring.
- [x] **T20:** `AlertSlotTest` (AC-8, AC-9) + `BrowseUiTest`'s slot assertion replaced;
      `IntendedActionRedirectTest` case (AC-11).
- [x] **T21:** `SubscribeToSearchTest` (AC-10, AC-12…AC-18).
- [x] **T22:** `SearchAlertListTest` (AC-19, AC-20).
- [x] **T23:** `PausedAlertTest` (AC-21…AC-23).
- [x] **T24:** `SearchAlertPrivacyTest` (AC-24), `NotificationIsolationTest` (AC-25), the AC-26 scans.
- [x] **T25:** Mutations (a)–(z) from AC-27, each run and recorded in the commit message.

## Docs
- [x] **T26:** `CLAUDE.md` status entry + a footgun block (*Notification imports nothing — its Search
      need is the `SearchCriteria` port; refuse, never drop — the opposite of `FilterRequest`, on
      purpose; criteria never rewritten; Paused is `droppedFrom(keptOf())` on read — never a column, a
      flag or an `archived_at` check in Notification; `save()` is `ON CONFLICT`, never a flush;
      `BrowseParameters` is the one shape parser and the one surviving-query builder; `/alerts` is
      1 + 2N + 3 statements, bounded by the cap; signed-in byte-equality tests must normalise `_token`
      inside `<main>`*); docs/infrastructure.md erasure-list line for `notification_search_alert`;
      `docs/roadmap.md` item 13 ticked with a one-line summary (items 13/14 wording already moved the
      token to 14, 2026-12-03); `FORboehpyk.md` chapter ("a new context, on purpose small"; "an alert
      is a saved URL"; "Search drops, Notification refuses"; "dormant, not pruned — and shown, from one
      definition").

## Verify
- [x] **T27:** `/verify` → reviewer PASS, AC-1…AC-28 checked, `make test` twice, CI-mode run green,
      the AC-28 Chromium hand-checks. *(2026-12-04: all done; the four Chromium hand-checks run with
      Playwright against the dev stack, 4/4 green.)*

## Deferred to slice 14 (`search-alert-match`) — not this slice
- The `ListingPublished` listener, the `SearchPort` id filter, and the matching adapter — the same
  `parse → facetSchemaFor → resolve` path as `SearchCriteriaForNotification`; a dormant alert
  (`droppedFrom()` non-empty) matches nothing.
- The alert mail and the Identity delivery adapter (address read at send time, D11).
- **The one-click unsubscribe link** (owner, 2026-12-03 — moved here from slice 13). Why it is needed:
  Gmail/Yahoo bulk-sender rules and CAN-SPAM/GDPR expect every alert mail to carry a working opt-out
  that needs **no sign-in** — `List-Unsubscribe: <https://…>` + `List-Unsubscribe-Post:
  List-Unsubscribe=One-Click` (RFC 8058), which the phase-2 spam gate checks. **Recommended starting
  point:**
  - **Token = HMAC-SHA256 of the alert id under `%kernel.secret%`** with a domain-separation prefix
    (`"notification.search_alert.unsubscribe:" ‖ id`), base64url, 43 characters; a `UnsubscribeToken`
    VO (the `ResetToken` shape) and an `UnsubscribeTokens` port (`for()`, `matches()` with
    `hash_equals`). **Derived, never stored.** Reasoning: the link must work **repeatedly** (mail
    clients may POST it more than once) and be printed in **every** mail, so a token stored hashed
    (ADR-0009/0011's shape) is impossible — slice 14 could not re-print it — and one stored plain is
    a capability sitting in every database dump. It needs no revocation: it dies with its alert (a
    valid link to a deleted alert is an idempotent 200). The inverse of ADR-0009 d.1 by the same
    reasoning — those tokens must be single-use and revocable; this one must not be.
  - **Cost:** rotating `APP_SECRET` breaks every unsubscribe link already mailed (the member can still
    cancel from `/alerts`) — a docs/infrastructure.md runbook line.
  - **Routes:** `GET /unsubscribe/alert/{id}/{token}` shows a button and **changes nothing** (mail
    scanners prefetch links — ADR-0011, ADR-0015); `POST` to the same URL cancels, **public and
    CSRF-free** (the provider POSTs with no cookie; the 256-bit token is the proof), returns **200**
    (RFC 8058 expects a 2xx), idempotent. Outside `^/alerts`; analytics block emptied; `noindex`; no
    route `requirements`. It becomes N-7's second door to `remove()`, loading nothing.
- ADR-0021 d.5's accepted event loss and ADR-0010's outbox trigger (re-opened by a listener).
- Whether renew / re-publish re-fires alerts; whether text alerts use the trigram fallback (Q9);
  a per-alert or per-member mail throttle.

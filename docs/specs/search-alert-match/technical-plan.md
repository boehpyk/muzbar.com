# Technical Plan: search-alert-match

> The *how*. Disposable. Written after the feature-spec is drafted, approved with it before any code.
> Follows DDD canonical order. Decisions are numbered **D1…** so ADR-0034 can cite them.

## Decisions

**D1 — The listener only enqueues; matching runs in the worker.** `Infrastructure/Notification/
EventListener/MatchAlertsOnListingPublished` (`#[AsEventListener(event: ListingPublished::class)]`)
dispatches `new MatchSearchAlerts($event->listingId()->toString(), $event->sellerId()->toString())`
on the default bus and nothing else — no read, no port. `MatchSearchAlerts` is routed to `async`
(`doctrine://default`), so a publish costs one more `INSERT`, whatever the number of alerts.
- It catches `\Throwable` and logs `error` with `listing_id`, `seller_id` (the
  `NotifyUserOnPasswordChanged` shape): the publish is committed; an escaping exception would turn
  it into a 500 for a listing that *is* public, and abort the dispatch loop.
- Lives in Notification's Infrastructure because the need is Notification's; it imports Listing's
  event (Infrastructure → another context's Domain is Deptrac-legal; `RelayForListing` precedent).
  Notification's Domain and Application never see `ListingPublished` — they see their own command.
- **Rejected — match inline in the request:** N alerts × ≤ 5 statements on the seller's publish POST,
  and a Search failure would be the seller's problem.
- **Rejected — a Notification handler listening directly** (Application code with
  `#[AsEventListener]`): Application may not import Symfony; and the event is Listing's language.

**D2 — The outbox trigger fired on its own example and is declined again (Q1, option A).** ADR-0010
§Alternatives: *"revisit when an event has a consequence the user cannot compensate for (a payment, a
search alert)."* Re-evaluated:
1. **Window (i), commit → dispatch,** is in-process: `holdSteady()` returns, the handler calls
   `dispatch()`, the listener calls `$bus->dispatch()`. No I/O between the commit and the enqueue
   except the enqueue itself. A process death there coincides with a visible outage (a deploy kill,
   OOM).
2. **Window (ii), the enqueue fails** — Postgres went away milliseconds after accepting the commit:
   the listener logs `error` → Sentry, with both ids.
3. **After the enqueue, everything is durable**: Messenger retries the match; N-11 makes retries
   safe; the mail has its own retries and the `failed` transport (window (iii) of the 2026-11-13
   amendment, unchanged).
4. **The consequence is compensable by the member's own action**: the listing is on `/browse` under
   the very search the alert saved. A missed notice is a convenience lost, not a promise broken —
   no money rides on it (that is what would re-fire the trigger: a paid alert tier).
- Option B (dispatch inside `holdSteady()` for this listener only — "an outbox for free" because the
  queue is in PostgreSQL) is recorded in ADR-0034 as the cheapest upgrade, with its cost: d.5 would
  become two rules, and the next listener that is not enqueue-only would act on rolled-back publishes.
- `ListingPublished`'s docblock: *"accepted while nothing listens"* → *"accepted with its first
  listener, which only enqueues (ADR-0034 d.2)"*.

**D3 — One definition of "matches": Search's fragment, one listing, exact text (S-20).**
- **`SearchPort::hit(FacetedQuery $query, string $listingId): ?ListingHit`** — new. `PostgresSearch::
  hit()` reads `now` once from `Clock`, takes `[$with, $body, $params, $types] = $this->matching(
  $query, null === $query->text() ? null : TextMatch::Exact, $now)`, and runs `$with.'SELECT l.id,
  l.title, l.price_amount, l.price_currency, l.published_at '.$body.' AND l.id = :listing'`. The row →
  `ListingHit` mapping is the one `search()` uses (extracted to a private static — one copy).
  `$listingId` is a UUID string the caller holds as a validated id (Search has no `ListingId` and
  does not gain one: the hit's id is a string too); docblock says so.
- **S-20 (new, Search):** *one listing matches a query iff the one fragment holds for it, with the
  exact text match. S-18's fallback does not apply* — it exists so a page is not empty; for one
  listing it would mean "fuzzy-match every non-match" (Q5).
- **The live predicate is not copied.** ADR-0031 says every new public reader adds it; this reader
  *reuses the fragment that has it*, so the count stays at four (AC-2's scan pins one literal each).
- **`SearchCriteria::matching(AlertCriteria $criteria, ListingId $listing): ?MatchedListing`** — new
  Notification port method, implemented in `SearchCriteriaForNotification`: the **same**
  `BrowseParameters::fromArray()` → `FilterRequest::parse()` → `facetSchemaFor()` →
  `FacetedQuery::resolve(…, 1)` path as `keptOf()`, extracted into one private `resolve(AlertCriteria):
  ?FacetedQuery` that both call (unknown/malformed category → `null` → `keptOf()` `[]`, `matching()`
  `null`). Then `hit()`, mapped to `MatchedListing`. Docblock: *call only for an alert that is not
  dormant — on a dormant alert this answers for the broader, surviving query* (D4).
- Cost: `keptOf()` ≤ 2 statements, `matching()` ≤ 2 + 1. The schema is read twice for a live alert.
  `ponytail:` *one resolution per alert (return the resolved query from keptOf's path) or a
  per-run schema memo by category, if the match run ever shows in the slow log.*

**D4 — Dormant matches nothing, decided by the one definition (N-9).** For each alert the handler
computes `$alert->criteria()->droppedFrom($this->search->keptOf($alert->criteria()))`; non-empty →
skip, **before** `matching()` is called. This is ADR-0033 d.4's contract, honoured: the dormancy
decision is `droppedFrom()`, Search is asked only what it keeps. N-9 is stated in `SearchAlert`'s
docblock as the consequence of N-8 (*"matching nothing"* was already in N-8's text; N-9 makes it a
numbered rule so a test and a mutation can name it).

**D5 — Never tell a member about their own listing (N-10, Q3).** `SearchAlert::isOwnListing(SellerId
$seller): bool` — `$this->subscriberId->toString() === $seller->toString()`. Two roles, two types,
compared by value (L-22's precedent in `Listing::enquire()`). Checked **first**: it costs no
statement. The seller id travels in the message from the event (Search never selects `seller_id`,
S-9, so it cannot come from the hit).

**D6 — One notice per member per listing, ever: a claim, then the mail, in one transaction (N-11,
Q2).**
- **Port `Domain/Notification/Port/AlertNotices`:** `once(SubscriberId $subscriber, ListingId $listing,
  \DateTimeImmutable $at, callable $tell): bool` — *records that the member is told about the listing
  and, only if that record is new, runs `$tell` in the same transaction; returns whether it ran.* The
  `holdSteady()` shape (a port that owns a transaction and takes the work as a closure).
- **Adapter `Infrastructure/Notification/Persistence/Dbal/DbalAlertNotices`:** `$connection->
  transactional()` → `INSERT INTO notification_alert_notice (subscriber_id, listing_id, noticed_at)
  VALUES (…) ON CONFLICT (subscriber_id, listing_id) DO NOTHING` → `rowCount() === 1` ? `$tell()` :
  nothing. DBAL, never an EM flush (a unique violation closes the EM).
- **Why one transaction:** `async` is `doctrine://default`, so the mail queued by `$tell` is an
  `INSERT` into `messenger_messages` in the claim's transaction (ADR-0010 2026-12-02 amendment
  point 1). In production the ledger and the queued mail cannot disagree: a failure rolls both back
  and the retry finds no claim. ADR-0032 d.6's order (claim → mail) is kept, so if `async` ever leaves
  PostgreSQL the leftover is one duplicate mail, not a lost one — the call site says so (point 2).
- **Per member, not per alert:** two overlapping alerts → one mail; re-publish after withdraw → no
  second mail to anyone already told, one for anyone who subscribed since (AC-12).
- **A claim is not an aggregate:** no behaviour, no transition, no rule beyond the key. So no Domain
  class, no mapping: an unmapped table in `schema_filter` (the `listing_attribute_value` precedent),
  hand-written migration, and AC-24's shape test as its only guard. ADR-0007 amendment.
- No retention: one row per mail sent. `ponytail:` *prune rows older than N days if the table ever
  matters — a pruned row lets a later re-publish mail again, which is acceptable.* On the erasure list.

**D7 — The mail is delivered by a port that delivers (ADR-0030 D4).** **Port `Domain/Notification/
Port/Subscribers`:** `tell(SearchAlert $alert, MatchedListing $listing): void` — *tells the alert's
subscriber, by email, about the listing.* **Adapter `Infrastructure/Identity/Integration/
SubscribersForNotification`** (with the address's owner): `UserRepository::findById(UserId::fromString(
$alert->subscriberId()->toString()))` → missing → `\RuntimeException` with **ids only**;
`TemplatedEmail` `to` the address, no `from` (mailer.yaml), **no `Reply-To`/`Cc`/`Bcc`**;
`email/search_alert_match.{txt,html}.twig`; context: title, price, currency, `listingUrl`
(`app_listing_show`, absolute), `searchUrl` (`app_browse` with `criteria()->toQuery()`, absolute),
`alertsUrl`, `unsubscribeUrl`; headers `List-Unsubscribe: <{unsubscribeUrl}>` and
`List-Unsubscribe-Post: List-Unsubscribe=One-Click` via `getHeaders()->addTextHeader()`. Subject
`New on muzbar: “{title}”` — header-safe because `ListingTitle` (L-3) refuses every control character.
Absolute URLs come from `DEFAULT_URI` (no request in the worker — CLAUDE.md footgun).
- **No seller data can reach it:** `MatchedListing` is built from `ListingHit`, which has no seller
  field (S-9).

**D8 — The run: all alerts, one pass, failures isolated, then thrown.** `MatchSearchAlertsHandler`
(Application/Notification):
```
$listing = ListingId::fromString(…); $seller = SellerId::fromString(…); $now = $clock->now();
foreach ($alerts->all() as $alert):
    try:
        if ($alert->isOwnListing($seller)) continue;                                  // N-10
        if ([] !== $alert->criteria()->droppedFrom($search->keptOf($alert->criteria()))) continue; // N-9
        $hit = $search->matching($alert->criteria(), $listing); if (null === $hit) continue;
        $notices->once($alert->subscriberId(), $listing, $now, fn () => $subscribers->tell($alert, $hit)); // N-11
    catch (\Throwable $e): $failed[$alert->id()->toString()] ??= $e
if ([] !== $failed) throw AlertsNotNotified::of($listing, array_keys($failed), first($failed))
    // Messenger: retries (warning), then `failed` + `critical` → Sentry; claimed members skip on retry
```
- **`SearchAlertRepository::all(): list<SearchAlert>`** — one statement, oldest first (`created_at,
  id`). `ponytail:` *no category pre-filter and no paging: every alert is evaluated on every publish
  (≤ 5 statements each). Pre-filter by the listing's lineage and page by id keyset at ~10 k alerts.*
- **No logger in Application** — `Psr\Log` is a vendor namespace, refused there by Deptrac's
  catch-all `Vendor` layer. The handler collects failures and throws one
  `Application/Notification/Exception/AlertsNotNotified` whose message names the listing id and the
  failed alert ids (**ids only**), `previous` = the first failure. Messenger logs each retry at
  `warning` and the exhausted failure at `critical` → Sentry (ADR-0013's one capture path) — the
  same signal the renewal job relies on, with no wrapper class.
- **Registered as a Messenger handler without Symfony in Application:** `services.yaml` tags the
  Application handler `messenger.message_handler` (handles inferred from `__invoke`'s type).
- Messenger's `DoctrineClearEntityManagerWorkerSubscriber` clears the EM after each message, so a
  long-lived worker reads fresh alerts every run.
- Renaming `MatchSearchAlerts` strands queued messages (PHP serializer) — CLAUDE.md line.

**D9 — Routing (Q1's other half).** `messenger.yaml`: `'App\Application\Notification\Command\
MatchSearchAlerts': async`; `when@test`: `sync` (the `SendEmailMessage` reason: no worker in tests,
and the match then runs inline after the publish's commit, so functional tests see the mail). The
prod routing is pinned by a YAML test (AC-15); the `async` queue is already watched by
`jobs.messenger` — a stopped worker now also delays alerts (CLAUDE.md line).

**D10 — The unsubscribe link: derived, never stored, an Infrastructure signature (Q10).**
- **`Infrastructure/Notification/Http/UnsubscribeLinks`** (`final readonly`, `#[Autowire(
  '%kernel.secret%')]`, `UrlGeneratorInterface`): `tokenFor(string $alertId): string` =
  `rtrim(strtr(base64_encode(hash_hmac('sha256', 'notification.search_alert.unsubscribe:'.$alertId,
  $secret, true)), '+/', '-_'), '=')` (43 chars); `urlFor(SearchAlertId): string` (absolute);
  `isValid(string $alertId, string $token): bool` = `hash_equals(tokenFor($alertId), $token)`.
  Used by the Identity mail adapter and the controller (Infrastructure → Infrastructure).
- **Why derived** (the slice-13 *Deferred* reasoning, adopted): the link must work **repeatedly**
  (providers may POST more than once), be **printed in every mail**, and die with its alert — a
  hashed stored token (ADR-0009/0011) could not be re-printed, a plain stored one is a capability in
  every dump. The inverse of ADR-0009 d.1 by the same reasoning: those must be single-use and
  revocable; this must not be.
- **Why Infrastructure, not a Domain port:** no state, no lifecycle, no rule but "the signature
  verifies" — CSRF's kind. The Domain rule is *who may delete an alert* (N-7), which gains a second
  door: **the holder of its unsubscribe link**. The Application handler trusts its caller the way
  `CancelSearchAlertHandler` trusts the session's subscriber id.
- **Cost:** rotating `APP_SECRET` 404s every mailed link (members can still cancel on `/alerts`) —
  infrastructure.md runbook line.

**D11 — The unsubscribe routes.** `Infrastructure/Notification/Http/Controller/UnsubscribeController`:
- `#[Route('/unsubscribe/alert/{id}/{token}', name: 'app_alert_unsubscribe', methods: ['GET',
  'POST'])]` — one route, **no `requirements`**, outside `^/alerts(/|$)` (no login), no
  `access_control` line, no CSRF (the provider POSTs with no cookie — the 256-bit token is the proof).
- Both methods: `isValid($id, $token)` first → else **one 404** (no statement).
- **GET:** renders `notification/unsubscribe.html.twig` — one `<form method="post">` with no
  action (= the same URL), one button *"Stop emails for this search"*; reads **nothing** (it does not
  even check the alert exists — "already gone" and "here" look the same, and nothing is revealed).
- **POST:** `UnsubscribeFromSearchAlertHandler(new UnsubscribeFromSearchAlert($id))` →
  `SearchAlertId::fromString()` (a malformed id cannot carry a valid token, but `InvalidSearchAlertId`
  → 404 anyway) → `SearchAlertRepository::remove()` (absent = no-op) → **200** with *"Done — you won't
  get emails for this search any more."* (RFC 8058 wants a 2xx; a redirect is not required and a 303
  would bounce a provider to a page it cannot use). The request body
  (`List-Unsubscribe=One-Click`) is ignored.
- Template: extends `base.html.twig`, `{% block analytics %}{% endblock %}`, `<meta name="robots"
  content="noindex">`, `<meta name="referrer" content="no-referrer">` (the token is in the URL).

**D12 — No new domain event, no new limiter.** Nothing reacts to a notice or an unsubscribe. The
unsubscribe route needs no limiter (a guess space of 2^256; a valid link deletes one alert, once).
The match run is bounded by the alerts table, not by a client.

## Domain layer (pure PHP)

- **`Notification`**
  - `Entity/SearchAlert` — **`isOwnListing(SellerId $seller): bool`** (N-10). Docblock gains
    **N-9** (*a dormant alert matches nothing — decided by `droppedFrom(keptOf())` before Search is
    asked whether it matches*), **N-10**, **N-11** (*a member is told about a listing at most once,
    however many of their alerts match and however often it is published — kept by
    `AlertNotices::once()`'s key*), and N-7's second door (*or the holder of its unsubscribe link*).
  - `ValueObject/ListingId`, `ValueObject/SellerId` — `use UuidIdShape;` + `malformed()` hooks;
    `Exception/InvalidListingId`, `Exception/InvalidSellerId`. Local copies (ADR-0019 d.2).
  - `ValueObject/MatchedListing` — `final readonly`: `id`, `title`, `price` (decimal string),
    `currency` (code); no validation (Search's output, read-only); **no seller field**.
  - Ports: `SearchCriteria::matching()` (D3); `SearchAlertRepository::all()` (D8); **new**
    `AlertNotices` (D6); **new** `Subscribers` (D7).
- **`Search`**
  - `Port/SearchPort::hit()` (D3) with S-20 in its docblock.

## Application layer

- **`Notification/Command/MatchSearchAlerts`** (`final readonly`: `string $listingId`, `string
  $sellerId`) — also the Messenger message (two scalars: serializes safely).
- **`Notification/Handler/MatchSearchAlertsHandler`** (`SearchAlertRepository`, `SearchCriteria`,
  `AlertNotices`, `Subscribers`, `Clock` — D8). Returns nothing. No transaction of its own;
  each claim is its own (D6). Idempotent by N-11.
- **`Notification/Command/UnsubscribeFromSearchAlert`** (`string $alertId`) +
  **`Handler/UnsubscribeFromSearchAlertHandler`** (`SearchAlertRepository`): `SearchAlertId::
  fromString()` → `remove()`. Docblock: *the caller has verified the unsubscribe link (N-7's second
  door); nothing here checks who.*

## Infrastructure layer

- **Search:** `PostgresSearch::hit()` + the shared row mapper; `SearchCriteriaForNotification::
  matching()` + the extracted private `resolve()`.
- **Notification persistence:** `DoctrineSearchAlertRepository::all()` (DQL `ORDER BY a.createdAt,
  a.id`); `Persistence/Dbal/DbalAlertNotices` (D6). `services.yaml` aliases for `AlertNotices`,
  `Subscribers`.
- **Migration** (hand-written, `VersionYYYYMMDDHHMMSS`): `CREATE TABLE notification_alert_notice
  (subscriber_id uuid NOT NULL, listing_id uuid NOT NULL, noticed_at timestamptz(0) NOT NULL,
  PRIMARY KEY (subscriber_id, listing_id))`; `down()` drops it. `doctrine.yaml` `schema_filter` gains
  `notification_alert_notice`.
- **Event listener:** `Infrastructure/Notification/EventListener/MatchAlertsOnListingPublished` (D1),
  with the `ponytail:` for Q9's command.
- **Messenger:** `messenger.yaml` routing (D9); `services.yaml`:
  `App\Application\Notification\Handler\MatchSearchAlertsHandler: { tags: [messenger.message_handler] }`.
- **Identity:** `Integration/SubscribersForNotification` (D7) + `templates/email/
  search_alert_match.txt.twig`, `.html.twig`.
- **HTTP:** `Notification/Http/UnsubscribeLinks` (D10), `Notification/Http/Controller/
  UnsubscribeController` (D11), `templates/notification/unsubscribe.html.twig`.
- **Listing:** `ListingPublished` docblock only (D2).

## Interface boundary & input contract

| Surface | Accepts | Rejects / returns |
|---|---|---|
| `ListingPublished` → listener | the event | never throws; enqueue failure → `error` log |
| `MatchSearchAlerts` (message) | two UUID strings from the event | malformed → `InvalidListingId`/`InvalidSellerId` → Messenger retry → `failed` (unreachable: they come from VOs) |
| `SearchPort::hit` | a resolved `FacetedQuery`; a UUID string | `null` when not a match (incl. not live) |
| `SearchCriteria::matching` | `AlertCriteria`, `ListingId` | `null` for no match or unknown category; **call only for a non-dormant alert** |
| `AlertNotices::once` | subscriber, listing, instant, callable | `false` (and `$tell` not run) when already told; `$tell`'s exception rolls the claim back and propagates |
| `Subscribers::tell` | alert, matched listing | `\RuntimeException` (ids only) for a missing account; mailer exceptions propagate |
| `GET /unsubscribe/alert/{id}/{token}` | any client, no cookie | invalid → 404; valid → 200 button page, no statement |
| `POST /unsubscribe/alert/{id}/{token}` | any client, no cookie, no CSRF, any body | invalid → 404; valid → 200 (deleted or already gone) |

**Frozen for later slices:** S-20 (`hit()` is exact-only and goes through `matching()`); N-11's key is
`(subscriber_id, listing_id)`; the unsubscribe URL shape and token derivation (changing either breaks
every link already mailed).

## Data & migrations

- **New table** `notification_alert_notice` (above). Unmapped, excluded by `schema_filter`, invisible
  to `migration.make` and `schema:validate` — AC-24 is its only shape guard; a column change is a
  hand-written migration **plus** an AC-24 update. No FK (ADR-0009). No index beyond the PK (the only
  read is the PK conflict).
- **No change to existing tables; no backfill.** Existing published listings are never matched
  (alerts look forward only). Deploy: **migrate before or with the code** — without the table every
  run fails into `failed` (publishing is unaffected).
- **Erasure list:** `notification_alert_notice` (which listings a member was told about) — ADR-0009
  amendment, infrastructure.md.

## Test plan

- **Domain unit:** `SearchAlertTest` (N-10, AC-4), `UuidIdShapeTest` ring (AC-3),
  `MatchSearchAlertsHandlerTest` (AC-5, AC-6 — recording doubles, `FrozenClock`),
  `UnsubscribeLinksTest` (AC-19 — pure, the literal pin + `hash_equals` scan),
  `MatchAlertsOnListingPublishedTest` (AC-14 — recording/throwing bus).
- **Integration / functional (DAMA, `ClearsRateLimiters`):**
  - `SearchHitTest` — AC-1, AC-2 (reuses `BrowseListingsTest`'s fixture style; `MovableClock` for the
    boundary; `QueryRecordingStatement` for one statement).
  - `AlertMatchTest` — AC-7…AC-13, AC-16 (through the real `/sell`, edit, publish, withdraw, renew
    pages and the real Catalog archive/restore/move handlers; `/browse` parity in AC-8; the throwing
    `Subscribers` double via the concrete service id + `disableReboot()`; the handler invoked directly
    for retries and AC-11).
  - `AlertMailTest` — AC-17, AC-18 (`MailerAssertionsTrait`; raw headers).
  - `UnsubscribeTest` — AC-20…AC-23 (a fresh client with no cookie for the POST; 404 parity
    normalised; `QueryRecordingStatement` for zero statements).
  - `AlertNoticeSchemaTest` — AC-24; `MessengerRoutingTest` — AC-15; isolation scans — AC-25.
- **Performance:** none on a request (D1). The run's budget is AC-16.

## Risks / open questions

1. **Every alert is evaluated on every publish** (D8). At 1 000 alerts ≈ 5 000 cheap statements in the
   worker per publish — seconds, off the request path. The `ponytail:` names the pre-filter and
   paging. Watch `jobs.messenger.oldest_due_age_seconds` after launch.
2. **The schema is resolved twice per live alert** (D3). Accepted for one code path; `ponytail:`.
3. **A burst of publishes queues behind mail.** Match messages and mail share the `async` queue; one
   worker. Fine at current volume; a second queue/worker is the upgrade.
4. **A failing alert is reported only once retries are exhausted** (D8: no logger in Application;
   Messenger's `critical` is the signal). A transient blip that a retry fixes leaves only `warning`
   lines — by design (ADR-0013).
5. **`List-Unsubscribe` must be DKIM-signed to count** for Gmail/Yahoo — the relay's job, proved at
   item 15's gate; this slice only emits the headers.
6. **Unsubscribe race:** a run that already loaded an alert may mail once after the member's
   unsubscribe. Accepted.
7. **ADR work (T0):** **new ADR-0034** — *Search-alert matching: an enqueue-only listener, Search's
   one fragment for one listing (S-20), one notice per member per listing claimed with the mail, a
   derived unsubscribe link* (D1–D12, alternatives, Q1's options B/C and what would re-open them).
   Dated amendments: **ADR-0010** (the outbox trigger met by its own named example and declined
   again — D2's four points; a second message kind on `async`, routed `sync` in test; a stopped worker
   now delays alerts), **ADR-0021** (d.5's loss accepted *with* a listener; the listener only
   enqueues), **ADR-0023** (`SearchPort::hit()`, S-20; Search's second Integration method), **ADR-0031**
   (a reader that reuses the fragment adds no copy — the count stays four), **ADR-0033** (N-9…N-11;
   N-7's second door; the slice-13 deferrals discharged — token as recommended, renew/re-publish,
   text exact-only), **ADR-0019** (the first cross-context *event* consumption: the listener sits in
   the consumer's Infrastructure and translates to the consumer's command; Domain/Application stay
   isolated), **ADR-0009** (erasure list + `notification_alert_notice`; `ListingId`/`SellerId`
   (Notification) in the ring; the derived token as the inverse of d.1), **ADR-0007** (an unmapped
   ledger table: no Domain class for a claim with no behaviour). **Constitution: no change.**

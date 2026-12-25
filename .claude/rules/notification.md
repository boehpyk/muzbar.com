---
paths:
  - "src/src/*/Notification/**"
  - "src/src/Infrastructure/Search/**"
  - "src/src/*/Search/ValueObject/**"
  - "src/src/Infrastructure/Identity/Integration/**"
  - "src/templates/notification/**"
  - "src/tests/**/Notification/**"
---

# Notification: search alerts and their mail

**Search alerts** ([ADR-0033](../../docs/adr/0033-search-alerts-a-notification-context-criteria-as-surviving-browse-parameters-dormant-not-pruned.md)):

- **Notification imports nothing from another context.** Its Domain/Application see only
  themselves and `App\Domain\Shared`; its need of Search is its own port, `SearchCriteria`, whose
  adapter lives with the policy's owner in `Infrastructure/Search/Integration`.
  `NotificationIsolationTest` proves it.
- **Refuse, never drop — the opposite of `FilterRequest`, on purpose.** A dropped criterion
  broadens every future mail. Never "align" `AlertCriteria::fromQuery()` with Search's parser; both
  call sites name the other (mutation (a)).
- **A new caller of `BrowseParameters::fromArray()` that writes must check `wellShaped`.** The shape
  parser drops hostile shapes (`f=x`, `q[]=x`) — fine for a page view, a silently broader alert for
  a write. `POST /alerts` 422s on it.
- **Criteria are written once, never rewritten** (N-8) — no prune, no sweep, no Catalog guard.
- **Paused is `droppedFrom(keptOf(…))` on read** — never a column, a flag, a job, or an
  `archived_at`/`catalog_` read in Notification (mutation (v); the isolation scan). A move out of the
  lineage archives nothing, so any second definition misses it. Slice 14 matches a dormant alert to
  nothing through the same path.
- **`save()` is `ON CONFLICT DO NOTHING`, never a flush** — a unique violation in a flush closes the
  EM (mutation (h)).
- **`BrowseParameters` is the one shape parser and the one surviving-query builder** —
  `/browse`, `POST /alerts` and `keptOf()` all use it; `BrowseParametersScanTest` is the only thing
  that catches a consumer rebuilding its own (mutation (w)). A browse-URL shape change is a change to
  stored alerts: `fromQuery()` moves with it, and existing `jsonb` rows must still parse.
- **`/alerts` is 1 + 2N + 3 statements** (≤ 44 at the cap, user refresh excluded) — labels read once
  per page; per-alert resolution is slice 14's path (`ponytail:` batch by category).
- **Stored criteria compare with `assertEquals`, never `assertSame`** — `jsonb` does not keep key order.
- **Cancel checks CSRF before ownership** (a wrong token is a 422 for any id), so 404-parity tests
  mint a valid token **per id** and compare `<title>` + `<h1>` (the test-env debug 404 embeds the
  test's call site).
- **Signed-in byte-equality tests on `/browse` must normalise `_token` inside `<main>`** — the 0-result
  slot's subscribe form carries a per-render CSRF token (ADR-0028 amendment).
- **`notification_search_alert` is on the erasure list**; no FK, orphans possible.
- **`criteria_key` is persisted, so `AlertCriteria::key()` must never drift** — a changed canonical
  form or `json_encode` flag makes every stored row miss `existsFor()` *and* `ON CONFLICT`, and a
  re-subscribe silently duplicates (slice 14: duplicate mails). `AlertCriteriaTest` pins Q0's key to
  a literal; changing it needs a `criteria_key` backfill migration in the same PR.

**Search-alert matching** ([ADR-0034](../../docs/adr/0034-search-alert-matching-enqueue-only-listener-one-fragment-one-notice-derived-unsubscribe.md);
runbook docs/infrastructure.md §*Notification: search-alert mail*):

- **The listener only enqueues.** No read, no port, no match in the publish request; it catches
  everything and logs ids only (mutation (l)). Matching N alerts belongs in the worker.
- **S-20: `hit()` is the fragment plus `AND l.id = :listing`, exact text only.** Never a second
  `WHERE`, a PHP predicate, or the similar (trigram) match. `SearchHitTest` pins `expires_at >= :now`
  and `l.status = 'published'` to one occurrence each in `PostgresSearch.php`.
- **Dormant before `matching()`, own listing first** (N-9, N-10). `matching()` on a dormant alert
  answers for the broader surviving query — its docblock says never call it then. The statement
  budget (`AlertMatchTest`) is what catches a reorder.
- **Claim, then mail, inside `once()`** — never mail outside the callable. If `async` ever leaves
  PostgreSQL, re-read `DbalAlertNotices` and the handler's call site.
- **`notification_alert_notice` is unmapped and in `schema_filter`** — `AlertNoticeSchemaTest` is
  its only shape guard; a column change is a hand-written migration plus that test. On the erasure
  list; no retention (`ponytail:`).
- **Renaming `MatchSearchAlerts` strands queued messages** (the serializer stores the class name).
- **A stopped `messenger-worker` now delays alerts as well as mail.**
- **Rotating `APP_SECRET` kills every mailed unsubscribe link** (members can still cancel on
  `/alerts`). The token's prefix, encoding and URL shape are frozen for the same reason.
- **The unsubscribe GET must stay read-free** — no lookup, no delete (scanners prefetch). No
  `requirements`, no CSRF, no route under `^/alerts`.
- **The mailer's message log resets on every request**, even with `disableReboot()` — harvest mails
  right after the request that sends them (`AlertMatchTest`).

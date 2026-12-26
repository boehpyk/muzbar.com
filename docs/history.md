# Build history

What each slice shipped, in order. Moved out of `CLAUDE.md` on 2026-12-25; add new slices at the end.
"This file" below means `CLAUDE.md` as it was then.

Status: **Phase 0 complete** (2026-07-23 → 07-24) · **Phase 1 complete** — `Identity` (7 of 7) · `Catalog` (3 of 3) · `Listing` (4 of 4) · **Phase 1 gate MET 2026-11-22** · **Phase 2 complete 2026-12-06** (latency MET, deliverability waived).

`identity-user-password-auth` (2026-07-26) shipped the repo's first Domain code — the `User`
aggregate, value objects, ports, two domain events, the first migration, and
register/login/logout/`/account`. `identity-email-verification` (2026-07-28) added the **second
aggregate**, `EmailVerificationRequest`, the first cross-aggregate reference by identity, async
mail over Messenger, and the `VerifiedAccountUserChecker` that finally enforces `User::isUsable()`
at login — without touching `User` at all.
Slice 2 passed `/verify` on 2026-07-28 after three fix iterations; it also configured
`framework.trusted_proxies`, which retroactively makes slice 1's `login_throttling` limiter work.

`identity-password-reset` (2026-07-29) added the **third aggregate**, `PasswordResetRequest` —
the same *shape* as slice 2's with **four rules deliberately inverted** (a replay is refused, a
reissue invalidates outstanding links, the GET mutates nothing, and the two saves go in the
opposite order). Established [ADR-0011](./adr/0011-password-reset-challenges-modelled-in-the-domain.md).
It is the first slice to touch `User` since slice 1, by exactly one property, one method, one
reader and one import — and the first where a successful use case in one context (reset) also
discharges a fact owned by another use case (email verification).

`identity-challenge-pruning` (2026-08-01) shipped the repository's **first `DELETE`** — a
`muzbar:identity:prune-challenges` console command designed for **host cron** (*the cron line is
deferred and not yet installed* — see the roadmap's deferred-activations section), sweeping overdue
rows from both challenge tables in bounded batches behind two per-aggregate port methods. It added **no new
type of any kind**: the Domain diff is one constant and one static per aggregate and nothing else.
It established [ADR-0012](./adr/0012-challenge-retention-and-recurring-background-work.md) and
discharged ADR-0009 decision 4's orphan clause (*answered*, not reversed — still no FK) and slice
3's `expires_at`-index note. It is also the first slice whose only failure symptom is silence, so
it carries its own signal: a backlog count that cannot be faked by a job that runs and does
nothing, a Redis heartbeat, and one log line per run including the all-zero ones.

`identity-password-changed-notification` (2026-11-13) gave `UserPasswordChanged` its first
listener, `NotifyUserOnPasswordChanged`, with **zero Domain and zero Application code**: a complete
event payload made a new consequence Infrastructure-only, and it is the **first mail without a
Domain port** — a port exists so the inside can reach the outside, and nothing inside calls this
one. Its catch has **no compensating action** (unlike the verification listener's resend form), so
its `error` log is the only signal; ADR-0010 gained an amendment recording that its outbox trigger
was met and declined.

`observability-sentry` (2026-11-13) closed the Sentry carry-over: **one capture path** — every
Monolog record at `error`+ becomes a scrubbed Sentry event — with zero Domain/Application code.
**Live in prod since 2026-11-13** (events verified from both `app` and `messenger-worker`). Runbook:
[docs/infrastructure.md](./infrastructure.md) §*Sentry (runbook)*; [ADR-0013](./adr/0013-error-tracking-hosted-sentry-one-capture-path.md).

`identity-google-oauth` (2026-11-14) put **a collection of value objects inside an aggregate** —
`User` holds `list<OAuthIdentity>` (jsonb) — and an invariant that exists only because of it:
**I-29, linking Google to an *unverified* account discards its password** (the pre-hijack defence;
deliberately not `changePassword()`, so no event and no mail). Passwords became optional
(`?HashedPassword`); a returning user is recognised by **`sub`, never the email**; I-5 was
**not** widened, because the predicted clause could never decide. Google never crosses into the
Domain: no port, the authenticator hands plain claims to `SignInWithOAuth`.
[ADR-0014](./adr/0014-google-sign-in-linked-identities-on-the-user-aggregate.md) + an ADR-0005 amendment.
**Not yet live:** needs the Google Console client and `GOOGLE_CLIENT_ID`/`_SECRET` in the box `.env`
(runbook: docs/infrastructure.md §*Google sign-in*); the deploy smoke check fails until then.

`identity-login-overlay` (2026-11-14) closed `Identity` with **no Domain or Application code, because
there was no domain**: "where was this visitor going?" is navigation state of one session. One
carrier (Symfony's session target path), **one writer** (`GET /login?_target_path=`), **one
validator** (`IntendedActionPath`), and every reader redirects through `HttpUtils`. The overlay is
`/login`'s `[data-auth-panel]` lifted into a native `<dialog>` by plain JS in `assets/app.js` — not
a Live Component (login must go through the firewall). `/profile` is a **placeholder** proving
target. [ADR-0015](./adr/0015-intended-action-redirect-and-login-overlay.md) + an ADR-0005 amendment.
Passed `/verify` on 2026-11-14 in two iterations; the one MAJOR finding was **two unkeepable ACs**
(AC-15, AC-19), amended in place with "the test won, on purpose". The JS overlay (AC-25) was checked
in a real Chromium, 8/8. ADR-0015 now records the accepted risk: **no GET route may change state on
behalf of the signed-in user** — any site can choose where a victim lands after signing in.

`catalog-category-tree` (2026-11-14, **passed `/verify` 2026-11-15 first time**) — Catalog slice 1 of 3: one
`Category` aggregate **per node** on an adjacency list, and the repo's **first cross-instance
invariants** (no cycles, depth ≤ `MAX_DEPTH = 4`), decided by the aggregate on facts read under one
tree-wide advisory lock. Admin CRUD under `/admin` (`ROLE_ADMIN`, granted only from the console).
[ADR-0016](./adr/0016-category-tree-per-node-aggregates-under-one-tree-lock.md) + ADR-0005/0009 amendments.

`catalog-attribute-schema` (2026-11-15, **passed `/verify` 2026-11-15 in two iterations** — fixed an
int4 cast on 64-bit bounds and `mb_strtolower` lengthening "İ" past `label_key`) — Catalog slice 2 of 3: the first
aggregate with **parts**, and the parts left. `Attribute` (four types: choice/number/boolean/text) and
`AttributeOption` are **separate aggregates** referencing by id, because a Brand list is unbounded
and options will be referenced from outside (listings, dependent Model options). Options are minted
by `Attribute::newOption()`; their set-rules (unique label C-17, never the last C-18) are
cross-instance invariants under the **same tree lock**. Definitions live once, on the defining
category. [ADR-0017](./adr/0017-attribute-schema-attributes-and-options-as-separate-aggregates.md)
+ ADR-0004/0016 amendments.

`catalog-schema-inheritance` (2026-11-16, **passed `/verify` 2026-11-16 in two iterations** — the
MAJOR was AC-7's context-isolation scan, claimed in a commit message but committed as an empty file) — Catalog slice 3 of 3, and the
first invariant spanning **two aggregate types and the tree at once**. A category's effective
schema is its own attributes plus every ancestor's, **derived over the lineage, never stored**
(C-22). **No overrides:** a code appears at most once along any branch (C-21) — an override would
be a second `Attribute` with its own id, and every Brand facet on an ancestor would split in two.
C-21 has **three doors** (define and recode on `Attribute`, move on `Category` — C-5's shape) and
no index; C-11 became its same-category case and `isCodeTaken()` was deleted. No migration, but a
**one-off pre-deploy query** (docs/infrastructure.md §*Catalog*). The bite proof's mutation (d)
was caught **only** by AC-14's descendant case.
[ADR-0018](./adr/0018-schema-inheritance-derived-along-the-lineage-codes-unique-per-branch.md)
+ ADR-0016/0017 amendments.

`listing-draft` (2026-11-17, **passed `/verify` 2026-11-17 in two iterations** — the MAJOR was title/description
accepting NUL and invalid UTF-8) — Listing slice 1 of 4, and the first slice where
**two bounded contexts depend on each other**. One `Listing` aggregate (seller, leaf category, title,
description, `Price`; status `Draft`) in `listing_listing`; `/sell`, "my drafts" and edit behind the
"Sell Gear" overlay trigger. **Leaf-only has two owners and three doors:** Listing decides L-2 on
draft/re-file; Catalog refuses delete (C-23) and gaining a child by create or move (C-24) of a
listed-on category. One tree lock, **two modes** — sellers shared, admins exclusive. Money is
**integer minor units** parsed in the Domain (`(int)(1.15 * 100)` is 114). Someone else's draft is
the same 404 as a missing one. All eight AC-33 mutations bit; 1436 tests.
[ADR-0019](./adr/0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md)
+ ADR-0007/0016 amendments.

`listing-attribute-values` (2026-11-18, **passed `/verify` 2026-11-20 first time** — 7 MINORs fixed
anyway, chiefly an explicit row lock under two concurrent saves of one draft) — Listing slice 2 of 4: a seller's
data now refers to Catalog's **schema**, not only its tree. Values are **parts** of `Listing`
(ADR-0017's test run again, opposite answer: nothing points at a value, a listing has dozens at
most), held as an immutable `AttributeValues` — **not** a Doctrine collection. The repository is
their only writer (delete-and-reinsert into the unmapped `listing_attribute_value`, one typed
column per kind, a `num_nonnulls` CHECK); a `postLoad` listener hydrates by reflection.
**Parsing that needs a fact:** `revise()` reads raw strings against `Categories::schemaOf()`
(L-6 → L-2 → L-10 drop-on-re-file → L-9 → assign; refuse, not drop, on an unchanged category).
Catalog refuses the three writes that would strand a value — C-25/C-26/C-27 — **by refusal now so
soft delete can come later** (`listing-schema-drift`). Blank = clear. All fourteen AC-28 mutations
bit; 1637 tests. [ADR-0020](./adr/0020-attribute-values-parts-of-listing-validated-against-catalog-schema-guarded-by-refusal.md)
+ ADR-0004/0007/0016/0018/0019 amendments.

`listing-publish` (2026-11-21, **passed `/verify` 2026-11-21 first time** — the one fix was
`StatusBlindGuardsTest` covering withdrawn listings for C-25/C-26/C-27, not only C-23/C-24) — Listing slice 3 of 4: the first page
anyone but its author can see, and the first **state machine inside an aggregate whose invariant's
force depends on the state**. `Draft → Published ⇄ Withdrawn` (L-12; nothing returns to `Draft`).
`required` bites (L-13) at `publish()` and at every `revise()` **while published**, against the
schema current **at that write** — so **never retroactive** needs no mechanism: a rule checked only
on writes cannot fire on a row nobody touches. Publish re-checks leaf and stored values
unconditionally (L-14); a published listing cannot be re-filed (L-15); `published_at` (L-16).
"Save and publish" is `ReviseListing::$publish` (no default) — one transaction. The first Listing
event, `ListingPublished` (ids + time, no listener), is released **inside** `holdSteady()` and
**dispatched after it returns**: "after save" there is not "after commit". The public page
`/listings/{id}` filters `status = 'published'` in SQL and **never selects `seller_id`** — privacy
as a column never read; one 404 for draft/withdrawn/unknown/malformed, for everyone. All fifteen
AC-28 mutations bit; 1746 tests.
[ADR-0021](./adr/0021-listing-lifecycle-in-the-aggregate-completeness-on-public-writes-dispatch-after-commit.md)
+ ADR-0008/0018/0019/0020 amendments.

`uuid-id-trait` (2026-11-21) — a refactor: the eleven copies of the UUID id shape became **one trait**,
`Shared\ValueObject\UuidIdShape`, **shared code without a shared type** — `self` in a trait is
the using class, so a cross-type `equals()` is still a `TypeError` (`UuidIdShapeTest`'s ring).
Each id keeps its own exception via a `malformed()` hook. One deliberate behaviour change: the two
challenge ids had drifted (no `D`) and now refuse `"<uuid>\n"`. The nine DBAL id types are deferred
(trigger: a fix made nine times). ADR-0009 amendment.

`listing-schema-drift` (2026-11-21, **passed `/verify` 2026-11-22 first time** — 3 MINORs fixed anyway, chiefly `keep` built from choice values only; six hand-checks in Chromium green) — Listing slice 4 of 4, and the
first slice that **weakens an invariant on purpose**: "every stored value is in force" is no longer
kept by refusal. `Attribute`/`AttributeOption` gain **archive/restore** (C-28; nullable
`archived_at`, a transition — hard delete stays non-existence, for unused rows only). An archived
name **stays reserved** (C-29), so restore takes no facts and is never refused. A value whose
attribute is not in the active schema is **dormant** (L-17): kept by a revise, dropped by a re-file,
read by no rule, shown nowhere, never stored as a flag. A value naming an archived option is
**stale**, not dormant: shown, refused at the next write and at publish (L-14 narrowed to in-force
values). C-18 counts **active** options. **C-27 is retired** — a move with values is allowed; what
leaves the lineage goes dormant and wakes if the move is undone. All fifteen AC-23 mutations bit;
1883 tests. [ADR-0022](./adr/0022-schema-drift-archive-reserved-names-dormant-values.md)
+ ADR-0004/0016/0017/0018/0020/0021 amendments.

`phase1-gate` (2026-11-22, **gate MET 2026-11-22**, **passed `/verify` first time** — 4 MINORs fixed anyway, chiefly a runbook rewrite that could silently have checked prod — restore rehearsed on the box, logged in
docs/infrastructure.md §*Rehearsal log*) — a **proof slice with zero production code**. `SchemaMutationGateTest` drives ADR-0004's bet through the real admin and seller pages: a
runtime-defined attribute reaches a pre-existing draft's form and a facet count, with no DDL and
every pre-existing row byte-identical. The gate query (`FACET_COUNT`, test-owned — Phase 2 lifts
it **with its fixture**) speaks "active" in four clauses, each with a fixture row only it excludes.
The `EXPLAIN` proves **usability, not choice**, and needed an `Index Cond` check: with seq scans off,
a full index scan "uses the index" while looking nothing up (mutation (f) survived until then).
API-key issuance moved to Phase 3. ADR-0004 amendment. 1892 tests.
**Phase 2 sliced 2026-11-22** into 15 deployable slices ([roadmap](./roadmap.md) §Phase 2).

`search-browse` (2026-11-22) — Search 1 of 15, and the first **bounded context with no aggregate**:
Search writes nothing, so it has no consistency boundary; what it has is a policy that can be wrong
(*which filters survive*, S-5; the page clamp, S-8), kept in the Domain as pure functions. **Parse,
don't validate, with two types:** `FilterRequest` (format) → `FacetedQuery::resolve()` (against the
`FacetSchema` the port reads); `SearchPort::search()` accepts only the second. `GET /browse`
(unstyled, JS-free, `noindex`): category subtree, choice + boolean facets, **disjunctive** counts,
20 per page, newest first, ≤ 5 + k statements. Search **reads Catalog's and Listing's tables
directly**, fenced (ADR-0023). The phase1-gate's `FACET_COUNT` + fixture **moved** into
`BrowseListingsTest`/`SearchIndexUsageTest`. All seventeen AC-25 mutations bit — (l) `SELECT l.*`
only after a select-star scan was added. 2019 tests.
[ADR-0023](./adr/0023-search-is-a-read-only-projection-over-catalog-and-listing-tables.md)
+ ADR-0002/0004/0019 amendments.

`search-range-facets` (2026-11-23, **passed `/verify` 2026-11-23 first time** — 1 MINOR fixed anyway: `max="9999999"` on the price inputs) — Search 2 of 15: **number facets** (unit, count, observed
range — disjunctive, folded into the **existing** count statement) and `r[<id>][min|max]` ranges
(`NumberRange`: never empty, swapped when inverted). **S-12 — a write rule is not a read rule:**
`NumberRules` bounds never clamp a read, or narrowing them would hide stored values (retroactivity
through the back door). **Price is compared only within one chosen currency** (ADR-0024, option A —
`Price` has no cross-currency order, so neither does Search); whole units → minor units in the
Domain (`PriceRange::inWholeUnits()`), bounds without a currency dropped. Search holds a
`Currency` **mirror** of Listing's, pinned by `CurrencyMirrorTest`. **`UAH` left Listing's
allow-list** (owner): sell default `EUR`, and a one-off **pre-deploy row check** (docs/infrastructure.md
§*Listing: one-off pre-deploy check for `search-range-facets`*) — **run and log it before deploying**.
All 23 AC-25 mutations bit; 2158 tests.
[ADR-0024](./adr/0024-price-is-compared-only-within-one-currency.md) + ADR-0019/0023 amendments.

`search-full-text` (2026-11-23) — Search 3 of 15: free text `q` on `/browse`. The vector lives in a
**Search-owned table written only by a database trigger** — `search_listing_text`, filled by
`trg_search_listing_text` on `listing_listing` in the writer's transaction, hidden from Doctrine by
`schema_filter` (ADR-0023 fence 5 replaced: Search's **PHP** still writes nothing). One fold
(`search_fold()`, an IMMUTABLE `unaccent` wrapper) for write and read; the query is built by
`search_tsquery()` = `plainto_tsquery('simple', …)` + `:*` on PostgreSQL's own last lexeme. **The
roadmap's "sanitize in PHP, then `to_tsquery`" was measured injectable**: `unaccent` turns the
letter `ʼ` into `'`. Text is a **filter**, not a ranker (newest first); trigram on the title only,
**only when the exact match finds nothing** — a page is never mixed, so no RRF. All 21 AC-21
mutations bit (three after strengthening — (j)'s union form at `/verify`); 2323 tests. **Before deploying, run and log the
extension/role check** (docs/infrastructure.md §*Search: full-text*).
[ADR-0025](./adr/0025-full-text-search-trigger-maintained-text-table-parser-built-query.md)
+ ADR-0002/0009/0023 amendments.

`search-benchmark` (2026-11-25) — Search 4 of 15, a **measurement slice**: one production command
(`muzbar:search:seed-benchmark`, which writes only through the real handlers and refuses any
database not named `*_bench`), a k6 script and a bench Compose override. **Latency is the verdict,
plans are the evidence** ([ADR-0026](./adr/0026-search-latency-proven-on-a-seeded-benchmark-database-on-the-box.md)):
on the box, 10 000 listings, the slowest statement runs in 57.5 ms, yet 50 closed-loop clients
**failed — CPU-bound** (p95 0.6–1.4 s, ~85 % of what 4 cores serve); a bigger FPM pool was slower.
**No index, no promoted column.** The owner re-read the budget as **10 req/s arriving** (Constitution
§7 now points at the ADR amendment; **re-run on the box 2026-11-28: PASS**, B1–B8 p95 46–97 ms, nothing queues). The 20-selection page is
**planner-bound** (1.4 s in `bind`, 26 ms executing), so `/browse` is **rate-limited, 30/min per IP**.
ADR-0002/0004 amendments.

`public-styles` (2026-11-26) — Search 5 of 15, **zero Domain/Application code** (presentation only).
sass-bundle (Dart Sass **1.69.7**, pinned by `composer.lock` — the bundle has no version option),
`public.scss` + a **plain-CSS** `tokens.css` (so Tailwind can read it later), `base.html.twig` **is
the public layout**; `admin/layout.html.twig` empties `stylesheets` and `analytics`, and every
`catalog/admin/*` extends it (`AdminLayoutTest` scans). **Found on the way: prod had never served
an asset** — the image never ran `asset-map:compile`, so the coming-soon CSS and `app.js` (the
login overlay) were 404s since launch; the image now compiles and `ls`-asserts, and `deploy.yml`
fetches `/login`'s stylesheet. Umami behind `UMAMI_SCRIPT_URL` + `UMAMI_WEBSITE_ID` (both or off),
never on admin or token URLs, query strings excluded, no consent banner (ADR-0003 amendment).
All ten (a)–(j) mutations bit; 2357 tests. ADR-0003/0006 amendments.

`listing-wizard` (2026-11-27, **passed `/verify` 2026-11-27 in three iterations** — the CRITICAL was an edit POST whose `details_for` named a third category silently clearing stored details, now a 422 (AC-16b); then a CSS class collision with the public page's `dl.listing-details`) — Phase 2 item 6 of 15, the repo's **first Stimulus code and first
Live Component**: choosing a category on `/sell` or the edit page morphs the Details beneath it,
basics and shared-attribute values kept. **The Live Component renders; the controller writes** —
`ListingForm` (`method: 'post'`, `ComponentWithFormTrait`, a `#[PreReRender]` `morph()`) has **no
`#[LiveAction]`** and injects only read models (`ListingFormIsolationTest` scans), so every save is
still the ordinary, JS-free POST through the same handlers under `holdSteady()`. **A UI limitation
had leaked into a Domain rule:** L-7's "no details yet" was about a form, not about gear — **L-7
amended**, `Listing::draft()` reads details by L-9 at birth, and `DraftListing` carries `attributes`
+ `publish` (draft-and-publish is one transaction; `ListingPublished` dispatched after it).
**`details_for`** (hidden, unmapped) is *which category the Details on this page were rendered for*:
the POST reads it from the raw body once, validates it against the offered choices, builds its form
for it, and publishes only when it equals the submitted category — so re-file + publish now works.
symfony/ux-live-component **3.8.1** (plan said 2.x), `@hotwired/stimulus` **3.2.2**, live
controller `fetch: lazy`; the image `ls`-asserts both and `deploy.yml` fetches the live controller.
All eighteen (a)–(r) mutations bit — (f) only after a test that calls `morph()` directly (the Live round trip re-extracts `formValues` and hides extra fields); (r) by hand; (s) — the AC-16b guard — added at `/verify`. 2438 tests.
[ADR-0027](./adr/0027-symfony-ux-under-assetmapper-live-component-renders-controller-writes.md)
+ ADR-0019/0020/0021 amendments.

`search-ui` (2026-11-27) — Phase 2 item 7 of 15, **zero Domain/Application/PHP code**: `/browse`
updates in place via a lazy Stimulus controller (`search`) that **re-requests the page's own URL**,
swaps `main.search-browse` and `pushState`s the response's `data-search-url` (the surviving query —
hostile params vanish after one click). **When the state is the URL, the page is the component** —
no Live Component, no Turbo, no fragment endpoint: one route, one response (AC-1 compares a
navigation and the controller's `fetch` byte-for-byte), so one update = one `browse` token. 400 ms
debounce, text box on submit only, superseded requests aborted; 429 stays and says so, any other
failure navigates. Meaning-derived control ids (`search-f-<attr>-<value>`) make focus survive the
swap; the status line lives outside `<main>`. 0-result state + an empty `search/_alert_slot.html.twig`
for `search-alert-subscribe` (13). Limit stays 30/min (Q2). All ten (a)–(j) mutations bit; 2461 tests.
[ADR-0028](./adr/0028-search-page-enhanced-by-re-requesting-itself-the-url-is-the-state.md)
+ ADR-0026/0027 amendments. AC-0 met: the 10 req/s box re-run **passed 2026-11-28**.

`seller-contact-handles` (2026-11-28) — Phase 2 item 8 of 15: **one person, two models.** The
seller's phone and Telegram live on a new Listing aggregate, **`SellerProfile`**, whose id **is**
the `SellerId` (no `nextIdentity()`; the PK is L-20 — ADR-0007 amendment) — not on Identity's
`User`. **L-18** (shown ⇒ a handle) is the aggregate's, checked before assignment; **L-19** (a
handle shows on the seller's published listings while ticked) is one `CASE WHEN p.<ch>_shown` per
channel in `findPublished()`, which now `LEFT JOIN`s `listing_seller_profile` **on `seller_id`
and still never selects it** — the privacy test widened by exactly that predicate (ADR-0021
amendment). Handles are **derived, never copied**: un-ticking is one row update. `/profile` moved
to `Infrastructure/Listing` (same path/route; ADR-0015 amendment); profile writes run **outside
`holdSteady()`** (ADR-0019 d.5 now binds writes of a `Listing`). VOs are ASCII whitelists with
`/D`, no `/u`; the first-save PK race is a 409. All 18 (a)–(r) mutations bit; 2574 tests.
[ADR-0029](./adr/0029-seller-contact-handles-a-seller-profile-in-listing-derived-on-the-public-read.md)
+ ADR-0007/0009/0015/0019/0021 amendments.

`ops-queue-age-readiness` (2026-11-29) — Phase 2 item 9 of 15, **zero Domain/Application code**
(the predicate that can be wrong is Messenger's, over Messenger's table — no aggregate owns it).
`/health/ready` gains `jobs.messenger = {stale, oldest_due_age_seconds, due, failed}` — **body only,
never the status code** (ADR-0012's rule). *Due* is the transport's own polling predicate
(`queue_name='default'`, `available_at <= now`, not held unless held > 3600 s); age runs from
**`available_at`**, never `created_at`. `stale` = age > 600 s **or unreadable** (a class constant,
no env var). One statement, no index, no migration. **Carry-over 4 closed: `failed` is never
pruned.** `deploy.yml` now fails unless the worker stays `running` with an unchanged
`RestartCount` across 15 s (the empty-queue crash loop). All 13 mutations bit; 2591 tests.
ADR-0010 amendment + ADR-0012 cross-reference. **Owner, after deploy:** an external keyword monitor
on `"messenger":{"stale":true` and the stop-the-worker hand-check (docs/infrastructure.md
§*Outgoing mail & the queue*).

`seller-contact-relay` (2026-12-01) — Phase 2 item 10 of 15: "Message the seller", **one round,
answered through muzbar** (ADR-0030 option B). A new Listing aggregate, **`Enquiry`**, minted by
**`Listing::enquire()`** (L-21 published, L-22 not your own — compared by value, two roles are two
id types); `answer()` L-23/L-24, `report()` L-27/L-28 (a repeat is a no-op). **A port names a need,
not data:** Listing's `Relay` *delivers*; its adapter `Infrastructure/Identity/Integration/
RelayForListing` is the only place either address exists. The enquiry mail has **no `Reply-To`**;
the answer mail's `Reply-To` is **the seller** (L-25) — the reveal is the seller's choice. **The
text is never stored, logged or evented** (no event at all: the mail *is* the use case). Send
**saves then relays**, answer **relays then saves** — ADR-0009's rule, opposite answers, one slice.
**One text type, two doors:** `MessageText::firstMessage()` refuses links (L-26, a probe over
folded dots and stripped `\p{Cf}`, a TLD list with a recorded ceiling); the answer uses
`fromString()`. Three limiters keyed by **ids, not IP** (10/h, 20/day per sender, 20/day per
listing), consumed only after the 404 check, a valid form and L-22 (an own-listing refusal costs no token). "Report as spam" is **a fact, not a
verdict** — the owner reads `muzbar:listing:spam-reports`. All 33 AC-31 mutations bit (47
variants); 2823 tests. [ADR-0030](./adr/0030-seller-contact-relay-an-enquiry-in-listing-relayed-through-a-port-that-delivers.md)
+ ADR-0009/0010/0015/0019 amendments.

`listing-expiry` (2026-12-02, **passed `/verify` 2026-12-02 first time** — 1 MINOR fixed anyway: "Your listings" flagged expired with `expires_at < :now`, NULL on a published row with no expiry; now `(expires_at >= :now) IS NOT TRUE`) — Phase 2 item 11 of 15: **expired is a predicate, not a status.**
`listing_listing.expires_at` (L-29: set by `publish()` to `publishedAt + 30 d` and by `renew()` to
`now + 30 d`, nothing else; null exactly when never published). **Live** (L-30) =
`Published ∧ now ≤ expiresAt` — live *at* the expiry second — in **three** readers:
`Listing::isLiveAt()`, `findPublished()` (public page + contact) and `PostgresSearch::matching()`
(S-19). No job, no sweep, no `ListingStatus::Expired`: an expired listing is still `Published` for
every write rule. **"Now" is the `Clock`'s, bound as `:now`** — read once per `search()` — never
`now()` (scans in both isolation tests). **Renew** (L-31, "Your listings", `POST
/sell/drafts/{id}/renew`) passes publish's gate (shared `assertPublishable()`), always from now,
never moves `published_at`, records no event, runs inside `holdSteady()`. L-21 narrowed to live.
Backfill = deploy time + 30 d (**run the post-deploy check**, docs/infrastructure.md §*Listing:
`expires_at` backfill*). **The suite was a time bomb** — fixtures published at fixed November dates;
`ListingFactory::defaultPublishedAt()`/`yesterdayAt()` are relative now. All 19 (a)–(s) mutations
bit; 2922 tests. [ADR-0031](./adr/0031-listing-expiry-a-predicate-on-a-stored-instant-renew-rechecks-like-publish.md)
+ ADR-0021/0023/0030 amendments.

`listing-renewal-reminder` (2026-12-03, **passed `/verify` 2026-12-03 first time** — 4 MINORs fixed anyway, chiefly AC-8's test asserting `skipped = 0` against the AC's 1, and the runbook now saying a failed scheduled tick is never retried and never lands in `failed`) — Phase 2 item 12 of 15: **the first recurring job a user
would notice failing**, and the repo's **first Symfony Scheduler** — one schedule in git
(`Infrastructure/Scheduling/DefaultSchedule.php`, the recipe's `src/Schedule.php` deleted), consumed
by the existing `messenger-worker` (`scheduler_default` before `async`), one anchored hourly
`RunCommandMessage` at :23 UTC (ADR-0012 d.5 amended; the deferred prune cron can join it). Three days
before `expires_at` the seller gets one mail linking "Your listings" (no token, no route). **The mark
is the `expires_at` it warned about** (`renewal_reminded_for`, L-33): a renew moves `expires_at`, so
the next period is due with no reset code. `Listing::remindToRenew()` decides L-32; the write is a
**compare-and-set `UPDATE` of one column, never `save()`** (`saveRenewalReminder()`) — `save()`
rewrites every field and value from the loaded copy, reverting a seller's edit made in between.
**Claim, then mail, inside `holdSteady()`**: `async` is `doctrine://default`, so the mark and the
queued mail are one commit — a third answer to ADR-0009's order. No lock (the claim wins once), no
event, no VO; abort on first failure (`ponytail:`). Signals: `jobs.renewal_reminders.overdue`
(due > 3 h, unreminded), a Redis heartbeat, one INFO line per run. The selection is the **fourth
copy of "live"**. Constitution §4 amended (Listing owns the reminder). All 19 (a)–(s) mutations bit;
2996 tests. **Owner, after deploy:** the second keyword monitor and the backfill-wave check
(docs/infrastructure.md §*Listing: renewal reminders*).
[ADR-0032](./adr/0032-renewal-reminders-on-scheduler-a-claim-then-mail-in-one-transaction.md)
+ ADR-0010/0012/0019/0031 amendments.

`search-alert-subscribe` (2026-12-03, **passed `/verify` 2026-12-04 first time** — 2 MINORs fixed anyway, chiefly pinning Q0's `criteria_key` to a literal) — Phase 2 item 13 of 15, and the **first code in a fourth
bounded context, `Notification`, on purpose small**: one aggregate, `SearchAlert` (subscriber id +
criteria; immutable — cancel and subscribe again), no event, no mail (slice 14). **An alert is a
saved URL:** `AlertCriteria` is the browse URL's **surviving** parameters (`category`, `f`, `r`,
`price`, `q` — never `page`), canonical, stored as exactly `toQuery()` in `jsonb`; `key()` (SHA-256)
is N-4's dedupe key under `UNIQUE (subscriber_id, criteria_key)`. **Search drops, Notification
refuses** (D3): `fromQuery()` throws on anything malformed, the opposite of `FilterRequest` — each
call site names the other. N-4 before N-5 (`MAX_ALERTS = 20`) decided by the aggregate on facts;
`save()` is `INSERT … ON CONFLICT DO NOTHING`; the cap race is a `ponytail:`. **Dormant, not
pruned — and shown, from one definition** (N-8): criteria are never rewritten; Notification's
`SearchCriteria::keptOf()` asks Search what it keeps today (adapter
`Infrastructure/Search/Integration/SearchCriteriaForNotification`) and
`droppedFrom(keptOf(…))` non-empty is **Paused** on `/alerts` — derived on read, no column, no
Catalog guard, restore un-pauses with no code. **`BrowseParameters`** (extracted from
`BrowseController`) is the one shape parser and one surviving-query builder; it gained a
`wellShaped` flag so `POST /alerts` 422s on `f=x`/`q[]=x` instead of saving a silently broader
alert. Subscribe by POST from the 0-result slot (anonymous: overlay link back to the search);
`GET /alerts` (1 + 2N + 3 statements, ≤ 44 at the cap), `POST /alerts/{id}/cancel` (a delete, by
the subscriber only; one 404). Limiter `search_alert_subscribe` 10/h per user id, after CSRF and
parsing. Migration `Version20261203204203` — **migrate before or with the code**. All 26 AC-27
mutations (a)–(z) bit — (w) only by `BrowseParametersScanTest`'s scan; (a) only after a malformed
part was tried **beside a good one** (alone, N-3's empty-criteria refusal hid it). 3216 tests.
[ADR-0033](./adr/0033-search-alerts-a-notification-context-criteria-as-surviving-browse-parameters-dormant-not-pruned.md)
+ ADR-0009/0012/0015/0019/0022/0023/0028 amendments.

`search-alert-match` (2026-12-04, **passed `/verify` 2026-12-04 first time** — 2 MINORs answered in comments: `all()` hydrating every row before the per-alert isolation starts, and `AlertsNotNotified`'s `previous` sitting outside "ids only"; AC-27 hand-checks green with the real worker and Mailpit) — Phase 2 item 14 of 15: alerts fire. **`ListingPublished`'s first
listener only enqueues** (`MatchAlertsOnListingPublished` → one `MatchSearchAlerts` on `async`;
catches all, logs ids). **The outbox trigger fired on its own named example and was declined again**
— in-process window, Sentry on enqueue failure, a lost notice is on `/browse` anyway (ADR-0034 d.2).
The worker's `MatchSearchAlertsHandler` (tagged in `services.yaml`, no Symfony in Application) asks
per alert, cheapest first: **N-10** own listing (0 statements) → **N-9** dormant
(`droppedFrom(keptOf())`, before Search is asked) → **S-20** `SearchPort::hit()` = `matching()` +
`AND l.id = :listing`, **exact text only, no fifth copy of "live"** → **N-11** `AlertNotices::once()`:
`INSERT … ON CONFLICT DO NOTHING` into the unmapped `notification_alert_notice`, PK
`(subscriber_id, listing_id)`, **then the mail, in one transaction** (atomic only while `async` is
`doctrine://default`). Failures isolated, then one `AlertsNotNotified` (ids only) → Messenger
retries. Mail via `Infrastructure/Identity/Integration/SubscribersForNotification` (no `Reply-To`,
RFC 8058 `List-Unsubscribe` + `-Post`). **Unsubscribe link derived, never stored** — HMAC of the alert
id under `kernel.secret` (`UnsubscribeLinks`); `GET` one button, reads nothing; `POST` deletes, no
CSRF, 200; one 404. Migration `Version20261204120000` — **migrate before or with the code**. All 23
AC-26 mutations bit; 3311 tests.
[ADR-0034](./adr/0034-search-alert-matching-enqueue-only-listener-one-fragment-one-notice-derived-unsubscribe.md)
+ ADR-0007/0009/0010/0019/0021/0023/0031/0033 amendments.

`phase2-gate` (2026-12-06) — Phase 2 item 15, a **proof slice**: **latency gate MET** (box,
`adc2ee2`, 10 000 live + **10 000 expired** via the seeder's new `--expired`: B1–B8 load p95
61–152 ms; expired rows are 87 % of what S-19 removes; **B7 is the watch item**, its text table keeps
expired rows, so S-19's partial index would not help it). **Deliverability gate waived by the owner,
not met** — Gmail inbox, a fresh Yahoo inbox Spam with every check aligned (a day-old domain's
reputation); judged on real mail (AC-22, docs/infrastructure.md §*real-mail monitoring*). The gate
found that **prod had never delivered a mail**: the box `.env` lacked `MAILER_DSN` and `DEFAULT_URI`
(mailpit, `localhost` links) — `deploy.yml` now refuses that. Relay: Resend, sender
`no-reply@notifications.muzbar.com` ([ADR-0035](./adr/0035-transactional-mail-through-resend-over-smtp.md)).
`muzbar:ops:mail-check <address>` queues the two production mails. Prod nginx now resolves php-fpm
per request by the alias `muzbar-app` (a hand-recreated `app` had 502'd the site) and restarts on
deploy. ADR-0010/0026/0031 amendments.
**Phase 2 is complete.** **Phase 3 sliced 2026-12-07** into 11 slices ([roadmap](./roadmap.md) §Phase 3):
Directory → listing location + `search-near` → Billing (Stripe) → API; no `ROLE_BUSINESS` (ownership is the permission).

`directory-provider-profile` (2026-12-07, **passed `/verify` 2026-12-07 in two iterations** — the MAJOR was
an overtaken withdraw: `OptimisticLockException` uncaught there, a 500 + Sentry) — Phase 3 item 1 of 11, the **first code in `Directory`**,
and the first context since Identity with **no cross-context port**: one aggregate,
`ServiceProvider` (code) / "place" (UI), in `directory_service_provider`. `Listing`'s lifecycle
(`Draft → Published ⇄ Withdrawn`) **copied, not shared — and publish has no gate**: every required
field is required at birth. `GeoPoint` is two `double precision` columns behind a readonly
embeddable (decimal-only regex, rounded to 6 dp, never `-0`, never nullable; no PostGIS). Phone and
Telegram VOs and ADR-0029's **consent tick are copied** (D-8 shown ⇒ a handle; display by `CASE WHEN
*_shown` in SQL), plus `WebsiteUrl` (http(s), ASCII, punycode). The tick spans two columns, so
concurrent saves are guarded by a Doctrine **`version`** (D-13 → 409), not `SellerProfile`'s
full-row `UPDATE` (which would write `status` back and silently republish). Cap of **10 places**
per owner on a count, no lock (`ponytail:`). Owner pages under `/my-places` (anchored rule, 404 for
someone else's), public `/places/{id}` (one 404, 1 statement, never `owner_id`). "Add Studio"
overlay trigger. No event, no limiter, no `ROLE_BUSINESS`. All 27 AC-28 mutations bit; 3624 tests.
[ADR-0036](./adr/0036-directory-context-service-provider-copied-lifecycle-geopoint-two-doubles-tick-guarded-by-version.md)
+ ADR-0005/0009/0015/0029 amendments. **Migrate before or with the code** (`Version20261207183531`).

`directory-rooms-equipment` (2026-12-09) — Phase 3 item 2 of 11: **ADR-0017's test a third time,
and a third storage.** Rooms are **parts** of `ServiceProvider` (nothing points at a room, ≤ 20 per
place) — the repo's **first inner entity with a local identity**: `Room` (`final readonly`) with a
`RoomId`, because a JS-free edit form must name *which* room across requests and a position would
silently mean another room after a second tab's remove. Stored as **`jsonb` on the place row**
through `RoomListType`, the one encoder/decoder — not ADR-0020's table, which would be invisible to
the `version`: the list is **replaced, never mutated**, so the same flush writes `rooms` and checks
and bumps `version` (D-13 now covers rooms). D-15 (cap 20) and D-16 (names unique by `key()`) are
decided on the aggregate's own state — **no lock, no index, no overshoot**. Equipment is free text
(escaped `nl2br`). `Price`/`Currency` **copied** into Directory, unmirrored. Per-room pages under
`/my-places/{id}/rooms` (`PlaceRoomsController`); the edit page and `/places/{id}` stay one
statement. All 23 AC-31 mutations bit; 3815 tests. Migration `Version20261209194420` — **migrate before or with the code**.
[ADR-0037](./adr/0037-rooms-parts-of-service-provider-inner-entity-jsonb-guarded-by-version.md)
+ ADR-0017/0019/0020/0036 amendments.

`directory-map` (2026-12-10, **passed `/verify` 2026-12-11 first time** — 5 MINORs fixed anyway, chiefly a tile cache keyed on the query string, so `?r=<random>` was a pass-through to OSM; AC-20 (1)–(9) hand-checked in Chromium, Umami's real tracker included) — Phase 3 item 3 of 11: **`/places`, the public directory, a list
that becomes a map.** One route, one response, **one statement** (`DbalPlaces::published()`, named
columns, `COUNT(*) OVER ()`, `status = 'published'` in SQL, never `owner_id`), one `places` limiter
token (60/min per IP, before any statement). **The page is the component, a second time** (ADR-0028
d.6): the lazy `places-map` controller re-requests `/places?kind=…&bbox=…` and swaps `<main>`; the
**map lives outside `<main>`** so Leaflet survives every swap. The cards are the JS-free list; the
pins are the cards' own `data-lat`/`data-lng`. **A read clamps, a write refuses:** `BoundingBox`
(D-19/D-20) clamps a viewport to the planet — safe, because every stored `GeoPoint` lies inside it
and the planet cannot narrow (S-12's rule, "a read must never hide a stored row", opposite mechanics).
Bad `kind`/`bbox`/`page` are **dropped**, never refused. **No `MapPort`** — nothing inside calls a map
vendor; the browser asks nginx. **Tiles: an nginx cache of OSM raster tiles that forwards no client
header** (`proxy_pass_request_headers off`) — ADR-0003 d.4 stays true by construction. Pin picker
split out as 3b. **Measured, not guessed:** 10 000 places, every case a seq scan in ≤ 7.8 ms — **no index, no migration**. All 23 AC-26 mutations bit; 3932 tests.
[ADR-0038](./adr/0038-directory-map-osm-raster-tiles-through-an-nginx-cache-places-is-the-component.md)
+ ADR-0003/0026/0027/0028/0036 amendments. **Owner, before deploy:** set `TILE_PROXY_CONTACT` in
the box `.env` (deploy refuses it empty; docs/infrastructure.md §*Directory: map tiles*).

`directory-pin-picker` (2026-12-11, **passed `/verify` 2026-12-11 first time** — 3 MINORs fixed anyway, chiefly the map's `keyboard: false`: a focusable map that only pans was a dead tab stop) — Phase 3 item 3b, **zero Domain/Application/PHP logic**: a
lazy `pin-picker` Stimulus controller on the place form. **The map suggests; the form decides** — a
click or a drag types `toFixed(6)` of a `wrap()`ped point into the two coordinate inputs and does
nothing else (no fetch, no submit, no event); the POST stays the only write path and
`GeoPoint::fromInput()` the only parser. Typed values move the pin on `change` only, judged by
`GeoPoint`'s grammar **copied for display** (`PinPickerScanTest` reads the pattern from
`GeoPoint.php`). Generic contract (two input targets, a hidden map target, a `default` value) so
`listing-location` can mount it. Tile constants **copied** from `places_map_controller.js`
(`ponytail:` extract at a third map). ADR-0038/0027 amendments.

`listing-location` (2026-12-12) — Phase 3 item 4: **a private seller's pin is often their home, so
the Domain cannot hold it.** `Listing\ValueObject\Location` snaps to a **0.05° grid** (≈ 5.6 km) in
its only input constructor — range checked **before** the snap, `round()` never `floor()`, outer
`round(…, 2)` and `+ 0.0` against float noise and `-0` — so the row, logs and page see an **area**
(L-34). **Optional and whole** (L-35): none or both, half a pair refused, **never required** at
publish (one line in `assertPublishable()` later, non-retroactive). `draft()`/`revise()` take
`?Location` with no default and the commands' `latitude`/`longitude` have none — **revise
replaces, blank clears, so edit pre-fills**. Grammar **copied** from `GeoPoint` under another name
(`PinPickerScanTest` pins it). **Two nullable doubles + a hand-added CHECK**, not an embeddable
(Doctrine hydrates a null one as an object of nulls; ADR-0007 amendment); no index, no backfill.
Public page: `Area: 59.35, 18.05` as an **OSM link, zoom 12, no marker**, same one statement. The
pin picker sits **inside the `ListingForm` Live Component**: `setPin` dispatches a bubbling `change`
(under a `writing` flag `sync` ignores) and the map wrapper is `data-live-ignore` — no PHP change to
the component. Gazetteer rejected (a town label can be derived on read later). All 18 (a)–(r)
mutations bit; AC-20 hand-checked in Chromium.
[ADR-0039](./adr/0039-listing-location-a-grid-area-snapped-in-the-domain-optional-two-nullable-doubles.md)
+ ADR-0007/0019/0027/0038 amendments. **Migrate before or with the code** (`Version20261211214307`).

`search-near` (2026-12-12) — Phase 3 item 5: **"within N km" on `/browse`, and the searcher's
position gets the seller's treatment.** `Search\ValueObject\Near` (centre + radius) **copies**
`Location`'s grammar, range check and snap (`NearMirrorTest`, 2 400 inputs) but **drops** where
`Location` refuses (S-21); radii `RADII_KM = [10, 25, 50, 100, 250]`, anything else drops the whole
filter. The browser snaps too, **before** writing the inputs (`locate`, `toFixed(2)`), so a precise
fix never reaches a URL, a log or an alert. **S-22** is haversine in the **one fragment**, after
price, never omitted — compared as `hav ≤ sin²(km/2R)`, **no `asin`/`acos`**, antimeridian free;
`hit()` and alert matching get it with no code. `AlertCriteria` gains `near` (N-12) **last, absent
when absent** — Q0's key literal unchanged; a forged radius is **Paused**. One Twig `carried` for every
filter link. Seeder: ~80 % located via `crc32b` (never `mt_rand`), **B10** gating. No index, no
migration (`ponytail:` latitude band). All mutations (a)–(t) bit; one survivor was dead code
(removed). 4 201 tests. [ADR-0040](./adr/0040-search-near-a-snapped-centre-and-a-fixed-radius-haversine-in-the-one-fragment.md)
+ ADR-0023/0026/0028/0033/0039 amendments. **Box B10 run (AC-24) PASS 2026-12-12**: B1–B8 + B10
load p95 53–133 ms, B10 80 ms (a seq scan over all 21 500 rows); roadmap item 5 ticked.

`editorial-articles` (2026-12-20, **passed `/verify` 2026-12-20 first time** — 2 MINORs fixed anyway: the spec now says `ArticleSlugTaken::in()` words the slug-taken message, and the form's frozen-slug help is pinned to `ArticleSlugFrozen::MESSAGE`) — Phase 3 item 5b, and a **fifth bounded context, `Editorial`, that
is content, not commerce**: news, general articles, brand and model pages written by the admin in
Markdown. **One aggregate with a `kind`** (`News | General | Brand | Model`, fixed at birth — half
the URL and half the uniqueness key), not four: one concept filed in four sections. **No
cross-context port, no event, no lock, no `version`, no limiter** (one admin; every save is a whole
valid state). The lifecycle is `Listing`'s **copied a third time** (`Draft → Published ⇄
Unpublished`, own `ArticleStatus`, no gate) with one new difference: **`published_at` is set by the
first publish and never moves** (E-9) — here it is a public fact, the date on a news item and the
order of `/news`. **Slugs are unique per kind (`UNIQUE (kind, slug)`, every status), refused never
suffixed, and frozen once ever published** (E-10 keys on `publishedAt`, not the status — an
unpublished URL may already be linked), so no redirect table. Pre-check for the clean 422; the index
is the guarantee, and a lost race re-renders through `DbalArticles` (the EM is closed). Only drafts
may be hard-deleted (E-11, `assertDeletable()` — deletion here has a rule). **Markdown is rendered
in Infrastructure, on read** (`league/commonmark` 2.10.15, core only): E-13 — *what HTML may reach a
browser* — is a presentation rule with no Domain port; one Twig filter, `article_markdown`, is the
only `is_safe` output under `templates/editorial/` (`html_input: strip`, no unsafe links, images as
alt text, `rel="noopener"` on foreign hosts only). Public `/{news|articles|brands|models}[/{slug}]`:
one statement each, `status = 'published'` in SQL, one 404 for draft/unpublished/unknown/wrong-kind/
malformed — admins too; a non-canonical slug is a 404 with **no** statement. Indexable (meta
description, `og:*`, canonical), Umami on, one "News" nav link. Admin under `/admin/articles`
(ADR-0005's two locks), preview of the stored row through the public partial. All 27 AC-33
mutations bit — two first-pass survivors were test flaws, not code gaps. 4410 tests.
[ADR-0041](./adr/0041-editorial-context-one-article-with-a-kind-frozen-first-published-date-and-slug-markdown-in-infrastructure.md) + ADR-0006/0036 amendments.
**Migrate before or with the code** (`Version20261220193949`).

`admin-styles` (2026-12-21) — the deferred admin half of ADR-0006: **Tailwind v4** via
`symfonycasts/tailwind-bundle`, `assets/styles/admin.css` (palette from `tokens.css`, sources = admin
template dirs only, elements styled in `@layer base` so no admin template changed). `admin/layout.html.twig`
is now **its own document** — never extends `base.html.twig` — with a left menu (Categories; Articles +
one link per `ArticleKind`) and "View site"/"Sign out". `/admin` redirects to Categories. The image
builds and `ls`-asserts `admin-*.css`. ADR-0006 amendment.

`admin-moderation` (2026-12-21, **passed `/verify` 2026-12-21 first time** — 4 MINORs fixed anyway, chiefly a test for an overtaken place *reinstate* (only take-down's catch was exercised) and a rollback note that said `taken_down` rows still hydrate — they 500 under the old enum) — admin pages for **places** (all + one per `ProviderKind`) and
**listings**: browse (1 statement, filters dropped never refused), inspect, **take down**, reinstate.
**Relationship permission lives in the model, role permission at the edge:** `takeDown()`/`reinstate()`
take no user id; `ROLE_ADMIN` is ADR-0005's two locks. **`TakenDown` is a fourth status the owner
cannot leave** (L-36…L-38 / D-23…D-25, copied): owner `publish()` refuses (422), owner `withdraw()` is a
no-op, edits allowed. **A moderator never makes anything public** — reinstate → `Withdrawn`.
`taken_down_at` = *when*, kept by reinstate; no *who*, event, mail or reason. The listing write is a
**claim** (`saveModeration()`, CAS on the loaded status), never `save()`; the place write a flush under
the `version` (409-race → flash). Admin reads select `owner_id`/`seller_id` as **ids only**; the admin
place page shows only **ticked** handles. Slice 1 of 3 (`admin-users`, `identity-erasure` planned).
[ADR-0042](./adr/0042-moderation-a-roles-act-beside-ownerships-a-taken-down-state-a-moderator-never-makes-anything-public.md)
+ ADR-0005/0006/0019/0021/0036 amendments. **Migrate before or with the code** (`Version20261221120000`).

`admin-users` (2026-12-22, **passed `/verify` 2026-12-22 in two iterations** — the MAJOR was the account page's
pasteable `grant-role` line carrying the stored email, which may hold `$(…)`/backticks; now `<email>`) — admin slice 2 of 3:
`/admin/users` (list + `q` email search, one statement, `ILIKE … ESCAPE` with `%`/`_`/`\` escaped in PHP; `q` with
`\p{Cc}`/invalid UTF-8/> 180 chars dropped), show (1 statement, **has-password / has-Google as booleans in SQL — the
hash and `oauth_identities` never selected**), create (email only → `User::registerByAdmin()`: **no credential,
unverified** — **I-30**; **I-27 narrowed** to every *other* creation path; `UserRegistered` → the ordinary
verification mail; ignores `REGISTRATION_OPEN`), and two POSTs: verify-email (break-glass, from the web) and
send-password-link (the reset handler called directly — **not** the public per-IP limiter; I-21 still caps 3/h).
**Roles stay console-only** (Q1). `passwordDiscarded` is now `hasPassword()` at link time. The three admin
pagers are one partial, `admin/_pager.html.twig`. Moderation show pages link owner/seller ids to the account.
No migration. [ADR-0043](./adr/0043-account-administration-on-the-web-roles-stay-on-the-console-an-account-may-be-born-without-a-credential.md)
+ ADR-0005/0014 amendments.

`identity-erasure` (2026-12-22, **passed `/verify` 2026-12-22 in two iterations** — the MAJOR was queued/`failed`
`MatchSearchAlerts` keeping the erased seller's id) — admin slice 3 of 3: "Delete account" on the account page
(typed email, CSRF; **I-31** refuses an account holding `ROLE_ADMIN`). Identity's port **`PersonalDataHolder`**
has three adapters (`Listing`/`Directory`/`NotificationPersonalData`, collected by tag), each deleting only its own
tables with SQL; **no shared transaction, the account row last**, so a retry finishes. `QueuedMail` finds queued
**and `failed`** mail by serialised content (recipient, `Reply-To`, enquiry id), and other queued messages by the person's id. No event, mail, record or log.
`ErasureCompletenessTest` scans every table and fails on an unclassified one. No migration. All 20 mutations bit; 4603 tests.
[ADR-0044](./adr/0044-erasure-identity-orchestrates-each-context-deletes-what-it-holds-the-account-row-last.md)
+ ADR-0009/0010/0012/0019 amendments.

`admin-delete-listing` (2026-12-25) — "Delete listing" on the admin listing page: **any status, for good**, title
typed as confirmation (runs of spaces compared as one). No aggregate method and no ADR of its own (ADR-0012: nothing
refuses it). `ListingRepository::remove()` locks the row, then deletes waiting messages by listing id, enquiries,
values, listing. **`save()` now throws `ListingNotFound` for a listing deleted since it was loaded.** No migration.
11 of 12 mutations bit; (b) is equivalent (the transaction undoes it). ADR-0042/0044 amendments.

`gear-reference` S1+S2 (2026-12-25) — a curated **brand → model list** in `Editorial` (`GearBrand`, `GearModel`;
`/admin/gear`, `muzbar:editorial:import-gear`), joined to listings **by name on read, never stored**: one PHP key,
`MatchKey`. Choosing a Brand morphs the listing form and Model gets a native `<datalist>`; any text still saves.
**S3** (2026-12-25): `Article` gains **`Subjects`** (≤ 20 brands + 20 models, ids in `jsonb`, parts not an aggregate);
the "About" field (`Brand > Model` per line); a listing page shows ≤ 5 articles and an article page ≤ 6 live
listings, **model matches first, brand only when there are none**. Gear an article is about cannot be deleted.
[ADR-0045](./adr/0045-gear-reference-a-curated-brand-and-model-list-in-editorial-matched-by-name-on-read.md)
+ ADR-0017/0019/0021/0027/0031/0041 amendments. **Migrate before the code** (`Version20261225150000`, `Version20261225200000`).
`article-header-image` (2026-12-25) — Phase 3 item 5c: an article's one optional **header image** with required alt text
(E-14…E-16), and the shared picture base for 5d–5i. `HeaderImage` is a value in one nullable `jsonb` column; Editorial's
port `HeaderImages`, adapter `ArticleImages`, engine `Infrastructure/Media/MediaStore` (GD, in the request: JPEG, PNG or WebP,
≤ 10 MiB, ≤ 25 MP → two WebP files, upright, no metadata, **original not kept**). Files before the row, discards after it;
`muzbar:media:sweep` daily at 03:41 UTC, 7 days, **any doubt deletes nothing**. A `media` volume served by nginx at `/media/`;
`disk` in `/health/ready`; `make media.dump`. Shown in the section lists, on the article page and as `og:image`.
All 13 mutations bit; 25 MP uploads pass through FPM on the production image.
[ADR-0046](./adr/0046-images-files-in-a-volume-behind-a-port-per-context-processed-by-gd-in-the-request.md)
+ ADR-0032/0041/0044 amendments, Constitution §3. **Migrate before or with the code** (`Version20261225220657`).

`listing-photos` with `search-thumbnails` (2026-12-26) — Phase 3 items 5d and 5e: up to **5 photos** on a listing (add, remove,
make cover, in every status), the gallery and `og:image` on the public page, covers on "Your listings" and on `/browse`
(`l.photos->0`, no new statement; S-23), and admin removal. `Photos` is a value in one `jsonb` column (L-39…L-42). An upload is
decoded first, then the row is **locked, re-read and written in one column**, so parallel uploads can neither pass 5 nor lose a
photo. 100 uploads per member per 24 h. **Erasure deletes files before rows**, the one exception to M-4.
[ADR-0047](./adr/0047-listing-photos-values-on-the-listing-changed-under-a-row-lock-erasure-deletes-files-first.md)
+ ADR-0019/0042/0044/0046 amendments. **Migrate before or with the code** (`Version20261226160000`).

`place-photos` (2026-12-26) — Phase 3 item 5f: up to **10 photos** on a place (add, remove, make cover, in every status), the
gallery and `og:image` on its page, covers on the `/places` cards and "Your places", and admin removal. `Photos` is copied into
Directory as a value in one `jsonb` column (D-26…D-29). **Guarded by the place's `version`, not a lock**: the picture is stored
first and the place loaded after, so a conflict needs two saves within milliseconds; it is a flash, never a retry, and its
files wait for the sweep. `/places` reads covers in a subselect (the plain column spilled to disk). The gallery and controls
became two partials shared with listings, and the upload limit one bucket (`photo_upload`). No JavaScript, no new ADR:
ADR-0036/0038/0042/0044/0047 amendments. **Migrate before or with the code** (`Version20261226170000`).

`multi-file-upload` (2026-12-26) — Phase 3 item 5g: choose several photos at once on a listing's or place's edit page. One lazy
Stimulus controller (`photo_upload_controller.js`) posts the existing form **once per file, in turn**, and reads the edit page the
303 leads to: its flash is about that file, its Photos section shows the photos, a fresh token and whether there is room. So
**no PHP, route or JSON reply was added**, which listing-photos' plan D13 had expected. A refused file does not stop the batch; no
usable answer does ("not confirmed", never retried). `multiple` is set by the script, so without JavaScript nothing changes. The
server contract is pinned by `PhotoUploadContractTest`; **the loop itself is checked by hand**, there is no JavaScript runner.
No new ADR, no migration.

`article-body-images` (2026-12-27) — Phase 3 item 5i, built before 5h: pictures **inside an article's text**. "Add a picture to the
text" on the new and edit pages posts to `/admin/articles/pictures`, which answers a small HTML page with the finished Markdown;
`article_picture_controller.js` inserts it at the cursor (undo works), and without JavaScript the page opens in a new tab to copy from.
Only `/media/article-body/{key}-large.webp` with an existing file renders; `src`, `width` and `height` are ours, every other image stays
alt text (E-13 extended). **No row names a body picture, so nothing ever deletes one (M-6)**: its directory is unclaimed on purpose.
Editorial's Infrastructure only: no port, command, event, table or migration. No new ADR: ADR-0041/0046 amendments. Deploy order is free.

One Phase 0 item still carries over — the Claude Code hooks from
[docs/tooling.md](./tooling.md). Not covered by Sentry, by design: crash loops and pre-boot
failures (owned by the deploy's image + stays-up checks and `jobs.messenger.stale`).

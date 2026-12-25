# CLAUDE.md

Guidance for Claude Code working in this repository. Read the [Constitution](./docs/constitution.md)
before planning any feature — it is the source of truth for stack, architecture, and quality gates.

## Project

**muzbar.com** — a hyper-granular musical-instrument marketplace + local music-services directory.
Structured faceted search over structured data, on a single VDS, run by one person. Full product
intent: [docs/muzbar-PRD.md](./docs/muzbar-PRD.md).

Secondary goal (ranked, not incidental): **learn DDD + Symfony deeply.** Prefer the implementation
that teaches DDD honestly.

**Stack:** PHP 8.4 · Symfony 7 · Twig + Symfony UX (Live Components) · AssetMapper (Node-free) ·
Tailwind (admin UI) + hand-authored SCSS (public UI) · Doctrine · PostgreSQL 16 · Redis 7 ·
Docker Compose · Traefik · Nginx.

> Status: **Phase 0 complete** (2026-07-23 → 07-24) · **Phase 1 complete** — `Identity` (7 of 7) · `Catalog` (3 of 3) · `Listing` (4 of 4) · **Phase 1 gate MET 2026-11-22** · **Phase 2 complete 2026-12-06** (latency MET, deliverability waived).
> `identity-user-password-auth` (2026-07-26) shipped the repo's first Domain code — the `User`
> aggregate, value objects, ports, two domain events, the first migration, and
> register/login/logout/`/account`. `identity-email-verification` (2026-07-28) added the **second
> aggregate**, `EmailVerificationRequest`, the first cross-aggregate reference by identity, async
> mail over Messenger, and the `VerifiedAccountUserChecker` that finally enforces `User::isUsable()`
> at login — without touching `User` at all.
> Slice 2 passed `/verify` on 2026-07-28 after three fix iterations; it also configured
> `framework.trusted_proxies`, which retroactively makes slice 1's `login_throttling` limiter work.
> `identity-password-reset` (2026-07-29) added the **third aggregate**, `PasswordResetRequest` —
> the same *shape* as slice 2's with **four rules deliberately inverted** (a replay is refused, a
> reissue invalidates outstanding links, the GET mutates nothing, and the two saves go in the
> opposite order). Established [ADR-0011](./docs/adr/0011-password-reset-challenges-modelled-in-the-domain.md).
> It is the first slice to touch `User` since slice 1, by exactly one property, one method, one
> reader and one import — and the first where a successful use case in one context (reset) also
> discharges a fact owned by another use case (email verification).
> `identity-challenge-pruning` (2026-08-01) shipped the repository's **first `DELETE`** — a
> `muzbar:identity:prune-challenges` console command designed for **host cron** (*the cron line is
> deferred and not yet installed* — see the roadmap's deferred-activations section), sweeping overdue
> rows from both challenge tables in bounded batches behind two per-aggregate port methods. It added **no new
> type of any kind**: the Domain diff is one constant and one static per aggregate and nothing else.
> It established [ADR-0012](./docs/adr/0012-challenge-retention-and-recurring-background-work.md) and
> discharged ADR-0009 decision 4's orphan clause (*answered*, not reversed — still no FK) and slice
> 3's `expires_at`-index note. It is also the first slice whose only failure symptom is silence, so
> it carries its own signal: a backlog count that cannot be faked by a job that runs and does
> nothing, a Redis heartbeat, and one log line per run including the all-zero ones.
> `identity-password-changed-notification` (2026-11-13) gave `UserPasswordChanged` its first
> listener, `NotifyUserOnPasswordChanged`, with **zero Domain and zero Application code**: a complete
> event payload made a new consequence Infrastructure-only, and it is the **first mail without a
> Domain port** — a port exists so the inside can reach the outside, and nothing inside calls this
> one. Its catch has **no compensating action** (unlike the verification listener's resend form), so
> its `error` log is the only signal; ADR-0010 gained an amendment recording that its outbox trigger
> was met and declined.
> `observability-sentry` (2026-11-13) closed the Sentry carry-over: **one capture path** — every
> Monolog record at `error`+ becomes a scrubbed Sentry event — with zero Domain/Application code.
> **Live in prod since 2026-11-13** (events verified from both `app` and `messenger-worker`). Runbook:
> [docs/infrastructure.md](./docs/infrastructure.md) §*Sentry (runbook)*; [ADR-0013](./docs/adr/0013-error-tracking-hosted-sentry-one-capture-path.md).
> `identity-google-oauth` (2026-11-14) put **a collection of value objects inside an aggregate** —
> `User` holds `list<OAuthIdentity>` (jsonb) — and an invariant that exists only because of it:
> **I-29, linking Google to an *unverified* account discards its password** (the pre-hijack defence;
> deliberately not `changePassword()`, so no event and no mail). Passwords became optional
> (`?HashedPassword`); a returning user is recognised by **`sub`, never the email**; I-5 was
> **not** widened, because the predicted clause could never decide. Google never crosses into the
> Domain: no port, the authenticator hands plain claims to `SignInWithOAuth`.
> [ADR-0014](./docs/adr/0014-google-sign-in-linked-identities-on-the-user-aggregate.md) + an ADR-0005 amendment.
> **Not yet live:** needs the Google Console client and `GOOGLE_CLIENT_ID`/`_SECRET` in the box `.env`
> (runbook: docs/infrastructure.md §*Google sign-in*); the deploy smoke check fails until then.
> `identity-login-overlay` (2026-11-14) closed `Identity` with **no Domain or Application code, because
> there was no domain**: "where was this visitor going?" is navigation state of one session. One
> carrier (Symfony's session target path), **one writer** (`GET /login?_target_path=`), **one
> validator** (`IntendedActionPath`), and every reader redirects through `HttpUtils`. The overlay is
> `/login`'s `[data-auth-panel]` lifted into a native `<dialog>` by plain JS in `assets/app.js` — not
> a Live Component (login must go through the firewall). `/profile` is a **placeholder** proving
> target. [ADR-0015](./docs/adr/0015-intended-action-redirect-and-login-overlay.md) + an ADR-0005 amendment.
> Passed `/verify` on 2026-11-14 in two iterations; the one MAJOR finding was **two unkeepable ACs**
> (AC-15, AC-19), amended in place with "the test won, on purpose". The JS overlay (AC-25) was checked
> in a real Chromium, 8/8. ADR-0015 now records the accepted risk: **no GET route may change state on
> behalf of the signed-in user** — any site can choose where a victim lands after signing in.
> `catalog-category-tree` (2026-11-14, **passed `/verify` 2026-11-15 first time**) — Catalog slice 1 of 3: one
> `Category` aggregate **per node** on an adjacency list, and the repo's **first cross-instance
> invariants** (no cycles, depth ≤ `MAX_DEPTH = 4`), decided by the aggregate on facts read under one
> tree-wide advisory lock. Admin CRUD under `/admin` (`ROLE_ADMIN`, granted only from the console).
> [ADR-0016](./docs/adr/0016-category-tree-per-node-aggregates-under-one-tree-lock.md) + ADR-0005/0009 amendments.
> `catalog-attribute-schema` (2026-11-15, **passed `/verify` 2026-11-15 in two iterations** — fixed an
> int4 cast on 64-bit bounds and `mb_strtolower` lengthening "İ" past `label_key`) — Catalog slice 2 of 3: the first
> aggregate with **parts**, and the parts left. `Attribute` (four types: choice/number/boolean/text) and
> `AttributeOption` are **separate aggregates** referencing by id, because a Brand list is unbounded
> and options will be referenced from outside (listings, dependent Model options). Options are minted
> by `Attribute::newOption()`; their set-rules (unique label C-17, never the last C-18) are
> cross-instance invariants under the **same tree lock**. Definitions live once, on the defining
> category. [ADR-0017](./docs/adr/0017-attribute-schema-attributes-and-options-as-separate-aggregates.md)
> + ADR-0004/0016 amendments.
> `catalog-schema-inheritance` (2026-11-16, **passed `/verify` 2026-11-16 in two iterations** — the
> MAJOR was AC-7's context-isolation scan, claimed in a commit message but committed as an empty file) — Catalog slice 3 of 3, and the
> first invariant spanning **two aggregate types and the tree at once**. A category's effective
> schema is its own attributes plus every ancestor's, **derived over the lineage, never stored**
> (C-22). **No overrides:** a code appears at most once along any branch (C-21) — an override would
> be a second `Attribute` with its own id, and every Brand facet on an ancestor would split in two.
> C-21 has **three doors** (define and recode on `Attribute`, move on `Category` — C-5's shape) and
> no index; C-11 became its same-category case and `isCodeTaken()` was deleted. No migration, but a
> **one-off pre-deploy query** (docs/infrastructure.md §*Catalog*). The bite proof's mutation (d)
> was caught **only** by AC-14's descendant case.
> [ADR-0018](./docs/adr/0018-schema-inheritance-derived-along-the-lineage-codes-unique-per-branch.md)
> + ADR-0016/0017 amendments.
> `listing-draft` (2026-11-17, **passed `/verify` 2026-11-17 in two iterations** — the MAJOR was title/description
> accepting NUL and invalid UTF-8) — Listing slice 1 of 4, and the first slice where
> **two bounded contexts depend on each other**. One `Listing` aggregate (seller, leaf category, title,
> description, `Price`; status `Draft`) in `listing_listing`; `/sell`, "my drafts" and edit behind the
> "Sell Gear" overlay trigger. **Leaf-only has two owners and three doors:** Listing decides L-2 on
> draft/re-file; Catalog refuses delete (C-23) and gaining a child by create or move (C-24) of a
> listed-on category. One tree lock, **two modes** — sellers shared, admins exclusive. Money is
> **integer minor units** parsed in the Domain (`(int)(1.15 * 100)` is 114). Someone else's draft is
> the same 404 as a missing one. All eight AC-33 mutations bit; 1436 tests.
> [ADR-0019](./docs/adr/0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md)
> + ADR-0007/0016 amendments.
> `listing-attribute-values` (2026-11-18, **passed `/verify` 2026-11-20 first time** — 7 MINORs fixed
> anyway, chiefly an explicit row lock under two concurrent saves of one draft) — Listing slice 2 of 4: a seller's
> data now refers to Catalog's **schema**, not only its tree. Values are **parts** of `Listing`
> (ADR-0017's test run again, opposite answer: nothing points at a value, a listing has dozens at
> most), held as an immutable `AttributeValues` — **not** a Doctrine collection. The repository is
> their only writer (delete-and-reinsert into the unmapped `listing_attribute_value`, one typed
> column per kind, a `num_nonnulls` CHECK); a `postLoad` listener hydrates by reflection.
> **Parsing that needs a fact:** `revise()` reads raw strings against `Categories::schemaOf()`
> (L-6 → L-2 → L-10 drop-on-re-file → L-9 → assign; refuse, not drop, on an unchanged category).
> Catalog refuses the three writes that would strand a value — C-25/C-26/C-27 — **by refusal now so
> soft delete can come later** (`listing-schema-drift`). Blank = clear. All fourteen AC-28 mutations
> bit; 1637 tests. [ADR-0020](./docs/adr/0020-attribute-values-parts-of-listing-validated-against-catalog-schema-guarded-by-refusal.md)
> + ADR-0004/0007/0016/0018/0019 amendments.
> `listing-publish` (2026-11-21, **passed `/verify` 2026-11-21 first time** — the one fix was
> `StatusBlindGuardsTest` covering withdrawn listings for C-25/C-26/C-27, not only C-23/C-24) — Listing slice 3 of 4: the first page
> anyone but its author can see, and the first **state machine inside an aggregate whose invariant's
> force depends on the state**. `Draft → Published ⇄ Withdrawn` (L-12; nothing returns to `Draft`).
> `required` bites (L-13) at `publish()` and at every `revise()` **while published**, against the
> schema current **at that write** — so **never retroactive** needs no mechanism: a rule checked only
> on writes cannot fire on a row nobody touches. Publish re-checks leaf and stored values
> unconditionally (L-14); a published listing cannot be re-filed (L-15); `published_at` (L-16).
> "Save and publish" is `ReviseListing::$publish` (no default) — one transaction. The first Listing
> event, `ListingPublished` (ids + time, no listener), is released **inside** `holdSteady()` and
> **dispatched after it returns**: "after save" there is not "after commit". The public page
> `/listings/{id}` filters `status = 'published'` in SQL and **never selects `seller_id`** — privacy
> as a column never read; one 404 for draft/withdrawn/unknown/malformed, for everyone. All fifteen
> AC-28 mutations bit; 1746 tests.
> [ADR-0021](./docs/adr/0021-listing-lifecycle-in-the-aggregate-completeness-on-public-writes-dispatch-after-commit.md)
> + ADR-0008/0018/0019/0020 amendments.
> `uuid-id-trait` (2026-11-21) — a refactor: the eleven copies of the UUID id shape became **one trait**,
> `Shared\ValueObject\UuidIdShape`, **shared code without a shared type** — `self` in a trait is
> the using class, so a cross-type `equals()` is still a `TypeError` (`UuidIdShapeTest`'s ring).
> Each id keeps its own exception via a `malformed()` hook. One deliberate behaviour change: the two
> challenge ids had drifted (no `D`) and now refuse `"<uuid>\n"`. The nine DBAL id types are deferred
> (trigger: a fix made nine times). ADR-0009 amendment.
> `listing-schema-drift` (2026-11-21, **passed `/verify` 2026-11-22 first time** — 3 MINORs fixed anyway, chiefly `keep` built from choice values only; six hand-checks in Chromium green) — Listing slice 4 of 4, and the
> first slice that **weakens an invariant on purpose**: "every stored value is in force" is no longer
> kept by refusal. `Attribute`/`AttributeOption` gain **archive/restore** (C-28; nullable
> `archived_at`, a transition — hard delete stays non-existence, for unused rows only). An archived
> name **stays reserved** (C-29), so restore takes no facts and is never refused. A value whose
> attribute is not in the active schema is **dormant** (L-17): kept by a revise, dropped by a re-file,
> read by no rule, shown nowhere, never stored as a flag. A value naming an archived option is
> **stale**, not dormant: shown, refused at the next write and at publish (L-14 narrowed to in-force
> values). C-18 counts **active** options. **C-27 is retired** — a move with values is allowed; what
> leaves the lineage goes dormant and wakes if the move is undone. All fifteen AC-23 mutations bit;
> 1883 tests. [ADR-0022](./docs/adr/0022-schema-drift-archive-reserved-names-dormant-values.md)
> + ADR-0004/0016/0017/0018/0020/0021 amendments.
> `phase1-gate` (2026-11-22, **gate MET 2026-11-22**, **passed `/verify` first time** — 4 MINORs fixed anyway, chiefly a runbook rewrite that could silently have checked prod — restore rehearsed on the box, logged in
> docs/infrastructure.md §*Rehearsal log*) — a **proof slice with zero production code**. `SchemaMutationGateTest` drives ADR-0004's bet through the real admin and seller pages: a
> runtime-defined attribute reaches a pre-existing draft's form and a facet count, with no DDL and
> every pre-existing row byte-identical. The gate query (`FACET_COUNT`, test-owned — Phase 2 lifts
> it **with its fixture**) speaks "active" in four clauses, each with a fixture row only it excludes.
> The `EXPLAIN` proves **usability, not choice**, and needed an `Index Cond` check: with seq scans off,
> a full index scan "uses the index" while looking nothing up (mutation (f) survived until then).
> API-key issuance moved to Phase 3. ADR-0004 amendment. 1892 tests.
> **Phase 2 sliced 2026-11-22** into 15 deployable slices ([roadmap](./docs/roadmap.md) §Phase 2).
> `search-browse` (2026-11-22) — Search 1 of 15, and the first **bounded context with no aggregate**:
> Search writes nothing, so it has no consistency boundary; what it has is a policy that can be wrong
> (*which filters survive*, S-5; the page clamp, S-8), kept in the Domain as pure functions. **Parse,
> don't validate, with two types:** `FilterRequest` (format) → `FacetedQuery::resolve()` (against the
> `FacetSchema` the port reads); `SearchPort::search()` accepts only the second. `GET /browse`
> (unstyled, JS-free, `noindex`): category subtree, choice + boolean facets, **disjunctive** counts,
> 20 per page, newest first, ≤ 5 + k statements. Search **reads Catalog's and Listing's tables
> directly**, fenced (ADR-0023). The phase1-gate's `FACET_COUNT` + fixture **moved** into
> `BrowseListingsTest`/`SearchIndexUsageTest`. All seventeen AC-25 mutations bit — (l) `SELECT l.*`
> only after a select-star scan was added. 2019 tests.
> [ADR-0023](./docs/adr/0023-search-is-a-read-only-projection-over-catalog-and-listing-tables.md)
> + ADR-0002/0004/0019 amendments.
> `search-range-facets` (2026-11-23, **passed `/verify` 2026-11-23 first time** — 1 MINOR fixed anyway: `max="9999999"` on the price inputs) — Search 2 of 15: **number facets** (unit, count, observed
> range — disjunctive, folded into the **existing** count statement) and `r[<id>][min|max]` ranges
> (`NumberRange`: never empty, swapped when inverted). **S-12 — a write rule is not a read rule:**
> `NumberRules` bounds never clamp a read, or narrowing them would hide stored values (retroactivity
> through the back door). **Price is compared only within one chosen currency** (ADR-0024, option A —
> `Price` has no cross-currency order, so neither does Search); whole units → minor units in the
> Domain (`PriceRange::inWholeUnits()`), bounds without a currency dropped. Search holds a
> `Currency` **mirror** of Listing's, pinned by `CurrencyMirrorTest`. **`UAH` left Listing's
> allow-list** (owner): sell default `EUR`, and a one-off **pre-deploy row check** (docs/infrastructure.md
> §*Listing: one-off pre-deploy check for `search-range-facets`*) — **run and log it before deploying**.
> All 23 AC-25 mutations bit; 2158 tests.
> [ADR-0024](./docs/adr/0024-price-is-compared-only-within-one-currency.md) + ADR-0019/0023 amendments.
> `search-full-text` (2026-11-23) — Search 3 of 15: free text `q` on `/browse`. The vector lives in a
> **Search-owned table written only by a database trigger** — `search_listing_text`, filled by
> `trg_search_listing_text` on `listing_listing` in the writer's transaction, hidden from Doctrine by
> `schema_filter` (ADR-0023 fence 5 replaced: Search's **PHP** still writes nothing). One fold
> (`search_fold()`, an IMMUTABLE `unaccent` wrapper) for write and read; the query is built by
> `search_tsquery()` = `plainto_tsquery('simple', …)` + `:*` on PostgreSQL's own last lexeme. **The
> roadmap's "sanitize in PHP, then `to_tsquery`" was measured injectable**: `unaccent` turns the
> letter `ʼ` into `'`. Text is a **filter**, not a ranker (newest first); trigram on the title only,
> **only when the exact match finds nothing** — a page is never mixed, so no RRF. All 21 AC-21
> mutations bit (three after strengthening — (j)'s union form at `/verify`); 2323 tests. **Before deploying, run and log the
> extension/role check** (docs/infrastructure.md §*Search: full-text*).
> [ADR-0025](./docs/adr/0025-full-text-search-trigger-maintained-text-table-parser-built-query.md)
> + ADR-0002/0009/0023 amendments.
> `search-benchmark` (2026-11-25) — Search 4 of 15, a **measurement slice**: one production command
> (`muzbar:search:seed-benchmark`, which writes only through the real handlers and refuses any
> database not named `*_bench`), a k6 script and a bench Compose override. **Latency is the verdict,
> plans are the evidence** ([ADR-0026](./docs/adr/0026-search-latency-proven-on-a-seeded-benchmark-database-on-the-box.md)):
> on the box, 10 000 listings, the slowest statement runs in 57.5 ms, yet 50 closed-loop clients
> **failed — CPU-bound** (p95 0.6–1.4 s, ~85 % of what 4 cores serve); a bigger FPM pool was slower.
> **No index, no promoted column.** The owner re-read the budget as **10 req/s arriving** (Constitution
> §7 now points at the ADR amendment; **re-run on the box 2026-11-28: PASS**, B1–B8 p95 46–97 ms, nothing queues). The 20-selection page is
> **planner-bound** (1.4 s in `bind`, 26 ms executing), so `/browse` is **rate-limited, 30/min per IP**.
> ADR-0002/0004 amendments.
> `public-styles` (2026-11-26) — Search 5 of 15, **zero Domain/Application code** (presentation only).
> sass-bundle (Dart Sass **1.69.7**, pinned by `composer.lock` — the bundle has no version option),
> `public.scss` + a **plain-CSS** `tokens.css` (so Tailwind can read it later), `base.html.twig` **is
> the public layout**; `admin/layout.html.twig` empties `stylesheets` and `analytics`, and every
> `catalog/admin/*` extends it (`AdminLayoutTest` scans). **Found on the way: prod had never served
> an asset** — the image never ran `asset-map:compile`, so the coming-soon CSS and `app.js` (the
> login overlay) were 404s since launch; the image now compiles and `ls`-asserts, and `deploy.yml`
> fetches `/login`'s stylesheet. Umami behind `UMAMI_SCRIPT_URL` + `UMAMI_WEBSITE_ID` (both or off),
> never on admin or token URLs, query strings excluded, no consent banner (ADR-0003 amendment).
> All ten (a)–(j) mutations bit; 2357 tests. ADR-0003/0006 amendments.
> `listing-wizard` (2026-11-27, **passed `/verify` 2026-11-27 in three iterations** — the CRITICAL was an edit POST whose `details_for` named a third category silently clearing stored details, now a 422 (AC-16b); then a CSS class collision with the public page's `dl.listing-details`) — Phase 2 item 6 of 15, the repo's **first Stimulus code and first
> Live Component**: choosing a category on `/sell` or the edit page morphs the Details beneath it,
> basics and shared-attribute values kept. **The Live Component renders; the controller writes** —
> `ListingForm` (`method: 'post'`, `ComponentWithFormTrait`, a `#[PreReRender]` `morph()`) has **no
> `#[LiveAction]`** and injects only read models (`ListingFormIsolationTest` scans), so every save is
> still the ordinary, JS-free POST through the same handlers under `holdSteady()`. **A UI limitation
> had leaked into a Domain rule:** L-7's "no details yet" was about a form, not about gear — **L-7
> amended**, `Listing::draft()` reads details by L-9 at birth, and `DraftListing` carries `attributes`
> + `publish` (draft-and-publish is one transaction; `ListingPublished` dispatched after it).
> **`details_for`** (hidden, unmapped) is *which category the Details on this page were rendered for*:
> the POST reads it from the raw body once, validates it against the offered choices, builds its form
> for it, and publishes only when it equals the submitted category — so re-file + publish now works.
> symfony/ux-live-component **3.8.1** (plan said 2.x), `@hotwired/stimulus` **3.2.2**, live
> controller `fetch: lazy`; the image `ls`-asserts both and `deploy.yml` fetches the live controller.
> All eighteen (a)–(r) mutations bit — (f) only after a test that calls `morph()` directly (the Live round trip re-extracts `formValues` and hides extra fields); (r) by hand; (s) — the AC-16b guard — added at `/verify`. 2438 tests.
> [ADR-0027](./docs/adr/0027-symfony-ux-under-assetmapper-live-component-renders-controller-writes.md)
> + ADR-0019/0020/0021 amendments.
> `search-ui` (2026-11-27) — Phase 2 item 7 of 15, **zero Domain/Application/PHP code**: `/browse`
> updates in place via a lazy Stimulus controller (`search`) that **re-requests the page's own URL**,
> swaps `main.search-browse` and `pushState`s the response's `data-search-url` (the surviving query —
> hostile params vanish after one click). **When the state is the URL, the page is the component** —
> no Live Component, no Turbo, no fragment endpoint: one route, one response (AC-1 compares a
> navigation and the controller's `fetch` byte-for-byte), so one update = one `browse` token. 400 ms
> debounce, text box on submit only, superseded requests aborted; 429 stays and says so, any other
> failure navigates. Meaning-derived control ids (`search-f-<attr>-<value>`) make focus survive the
> swap; the status line lives outside `<main>`. 0-result state + an empty `search/_alert_slot.html.twig`
> for `search-alert-subscribe` (13). Limit stays 30/min (Q2). All ten (a)–(j) mutations bit; 2461 tests.
> [ADR-0028](./docs/adr/0028-search-page-enhanced-by-re-requesting-itself-the-url-is-the-state.md)
> + ADR-0026/0027 amendments. AC-0 met: the 10 req/s box re-run **passed 2026-11-28**.
> `seller-contact-handles` (2026-11-28) — Phase 2 item 8 of 15: **one person, two models.** The
> seller's phone and Telegram live on a new Listing aggregate, **`SellerProfile`**, whose id **is**
> the `SellerId` (no `nextIdentity()`; the PK is L-20 — ADR-0007 amendment) — not on Identity's
> `User`. **L-18** (shown ⇒ a handle) is the aggregate's, checked before assignment; **L-19** (a
> handle shows on the seller's published listings while ticked) is one `CASE WHEN p.<ch>_shown` per
> channel in `findPublished()`, which now `LEFT JOIN`s `listing_seller_profile` **on `seller_id`
> and still never selects it** — the privacy test widened by exactly that predicate (ADR-0021
> amendment). Handles are **derived, never copied**: un-ticking is one row update. `/profile` moved
> to `Infrastructure/Listing` (same path/route; ADR-0015 amendment); profile writes run **outside
> `holdSteady()`** (ADR-0019 d.5 now binds writes of a `Listing`). VOs are ASCII whitelists with
> `/D`, no `/u`; the first-save PK race is a 409. All 18 (a)–(r) mutations bit; 2574 tests.
> [ADR-0029](./docs/adr/0029-seller-contact-handles-a-seller-profile-in-listing-derived-on-the-public-read.md)
> + ADR-0007/0009/0015/0019/0021 amendments.
> `ops-queue-age-readiness` (2026-11-29) — Phase 2 item 9 of 15, **zero Domain/Application code**
> (the predicate that can be wrong is Messenger's, over Messenger's table — no aggregate owns it).
> `/health/ready` gains `jobs.messenger = {stale, oldest_due_age_seconds, due, failed}` — **body only,
> never the status code** (ADR-0012's rule). *Due* is the transport's own polling predicate
> (`queue_name='default'`, `available_at <= now`, not held unless held > 3600 s); age runs from
> **`available_at`**, never `created_at`. `stale` = age > 600 s **or unreadable** (a class constant,
> no env var). One statement, no index, no migration. **Carry-over 4 closed: `failed` is never
> pruned.** `deploy.yml` now fails unless the worker stays `running` with an unchanged
> `RestartCount` across 15 s (the empty-queue crash loop). All 13 mutations bit; 2591 tests.
> ADR-0010 amendment + ADR-0012 cross-reference. **Owner, after deploy:** an external keyword monitor
> on `"messenger":{"stale":true` and the stop-the-worker hand-check (docs/infrastructure.md
> §*Outgoing mail & the queue*).
> `seller-contact-relay` (2026-12-01) — Phase 2 item 10 of 15: "Message the seller", **one round,
> answered through muzbar** (ADR-0030 option B). A new Listing aggregate, **`Enquiry`**, minted by
> **`Listing::enquire()`** (L-21 published, L-22 not your own — compared by value, two roles are two
> id types); `answer()` L-23/L-24, `report()` L-27/L-28 (a repeat is a no-op). **A port names a need,
> not data:** Listing's `Relay` *delivers*; its adapter `Infrastructure/Identity/Integration/
> RelayForListing` is the only place either address exists. The enquiry mail has **no `Reply-To`**;
> the answer mail's `Reply-To` is **the seller** (L-25) — the reveal is the seller's choice. **The
> text is never stored, logged or evented** (no event at all: the mail *is* the use case). Send
> **saves then relays**, answer **relays then saves** — ADR-0009's rule, opposite answers, one slice.
> **One text type, two doors:** `MessageText::firstMessage()` refuses links (L-26, a probe over
> folded dots and stripped `\p{Cf}`, a TLD list with a recorded ceiling); the answer uses
> `fromString()`. Three limiters keyed by **ids, not IP** (10/h, 20/day per sender, 20/day per
> listing), consumed only after the 404 check, a valid form and L-22 (an own-listing refusal costs no token). "Report as spam" is **a fact, not a
> verdict** — the owner reads `muzbar:listing:spam-reports`. All 33 AC-31 mutations bit (47
> variants); 2823 tests. [ADR-0030](./docs/adr/0030-seller-contact-relay-an-enquiry-in-listing-relayed-through-a-port-that-delivers.md)
> + ADR-0009/0010/0015/0019 amendments.
> `listing-expiry` (2026-12-02, **passed `/verify` 2026-12-02 first time** — 1 MINOR fixed anyway: "Your listings" flagged expired with `expires_at < :now`, NULL on a published row with no expiry; now `(expires_at >= :now) IS NOT TRUE`) — Phase 2 item 11 of 15: **expired is a predicate, not a status.**
> `listing_listing.expires_at` (L-29: set by `publish()` to `publishedAt + 30 d` and by `renew()` to
> `now + 30 d`, nothing else; null exactly when never published). **Live** (L-30) =
> `Published ∧ now ≤ expiresAt` — live *at* the expiry second — in **three** readers:
> `Listing::isLiveAt()`, `findPublished()` (public page + contact) and `PostgresSearch::matching()`
> (S-19). No job, no sweep, no `ListingStatus::Expired`: an expired listing is still `Published` for
> every write rule. **"Now" is the `Clock`'s, bound as `:now`** — read once per `search()` — never
> `now()` (scans in both isolation tests). **Renew** (L-31, "Your listings", `POST
> /sell/drafts/{id}/renew`) passes publish's gate (shared `assertPublishable()`), always from now,
> never moves `published_at`, records no event, runs inside `holdSteady()`. L-21 narrowed to live.
> Backfill = deploy time + 30 d (**run the post-deploy check**, docs/infrastructure.md §*Listing:
> `expires_at` backfill*). **The suite was a time bomb** — fixtures published at fixed November dates;
> `ListingFactory::defaultPublishedAt()`/`yesterdayAt()` are relative now. All 19 (a)–(s) mutations
> bit; 2922 tests. [ADR-0031](./docs/adr/0031-listing-expiry-a-predicate-on-a-stored-instant-renew-rechecks-like-publish.md)
> + ADR-0021/0023/0030 amendments.
> `listing-renewal-reminder` (2026-12-03, **passed `/verify` 2026-12-03 first time** — 4 MINORs fixed anyway, chiefly AC-8's test asserting `skipped = 0` against the AC's 1, and the runbook now saying a failed scheduled tick is never retried and never lands in `failed`) — Phase 2 item 12 of 15: **the first recurring job a user
> would notice failing**, and the repo's **first Symfony Scheduler** — one schedule in git
> (`Infrastructure/Scheduling/DefaultSchedule.php`, the recipe's `src/Schedule.php` deleted), consumed
> by the existing `messenger-worker` (`scheduler_default` before `async`), one anchored hourly
> `RunCommandMessage` at :23 UTC (ADR-0012 d.5 amended; the deferred prune cron can join it). Three days
> before `expires_at` the seller gets one mail linking "Your listings" (no token, no route). **The mark
> is the `expires_at` it warned about** (`renewal_reminded_for`, L-33): a renew moves `expires_at`, so
> the next period is due with no reset code. `Listing::remindToRenew()` decides L-32; the write is a
> **compare-and-set `UPDATE` of one column, never `save()`** (`saveRenewalReminder()`) — `save()`
> rewrites every field and value from the loaded copy, reverting a seller's edit made in between.
> **Claim, then mail, inside `holdSteady()`**: `async` is `doctrine://default`, so the mark and the
> queued mail are one commit — a third answer to ADR-0009's order. No lock (the claim wins once), no
> event, no VO; abort on first failure (`ponytail:`). Signals: `jobs.renewal_reminders.overdue`
> (due > 3 h, unreminded), a Redis heartbeat, one INFO line per run. The selection is the **fourth
> copy of "live"**. Constitution §4 amended (Listing owns the reminder). All 19 (a)–(s) mutations bit;
> 2996 tests. **Owner, after deploy:** the second keyword monitor and the backfill-wave check
> (docs/infrastructure.md §*Listing: renewal reminders*).
> [ADR-0032](./docs/adr/0032-renewal-reminders-on-scheduler-a-claim-then-mail-in-one-transaction.md)
> + ADR-0010/0012/0019/0031 amendments.
> `search-alert-subscribe` (2026-12-03, **passed `/verify` 2026-12-04 first time** — 2 MINORs fixed anyway, chiefly pinning Q0's `criteria_key` to a literal) — Phase 2 item 13 of 15, and the **first code in a fourth
> bounded context, `Notification`, on purpose small**: one aggregate, `SearchAlert` (subscriber id +
> criteria; immutable — cancel and subscribe again), no event, no mail (slice 14). **An alert is a
> saved URL:** `AlertCriteria` is the browse URL's **surviving** parameters (`category`, `f`, `r`,
> `price`, `q` — never `page`), canonical, stored as exactly `toQuery()` in `jsonb`; `key()` (SHA-256)
> is N-4's dedupe key under `UNIQUE (subscriber_id, criteria_key)`. **Search drops, Notification
> refuses** (D3): `fromQuery()` throws on anything malformed, the opposite of `FilterRequest` — each
> call site names the other. N-4 before N-5 (`MAX_ALERTS = 20`) decided by the aggregate on facts;
> `save()` is `INSERT … ON CONFLICT DO NOTHING`; the cap race is a `ponytail:`. **Dormant, not
> pruned — and shown, from one definition** (N-8): criteria are never rewritten; Notification's
> `SearchCriteria::keptOf()` asks Search what it keeps today (adapter
> `Infrastructure/Search/Integration/SearchCriteriaForNotification`) and
> `droppedFrom(keptOf(…))` non-empty is **Paused** on `/alerts` — derived on read, no column, no
> Catalog guard, restore un-pauses with no code. **`BrowseParameters`** (extracted from
> `BrowseController`) is the one shape parser and one surviving-query builder; it gained a
> `wellShaped` flag so `POST /alerts` 422s on `f=x`/`q[]=x` instead of saving a silently broader
> alert. Subscribe by POST from the 0-result slot (anonymous: overlay link back to the search);
> `GET /alerts` (1 + 2N + 3 statements, ≤ 44 at the cap), `POST /alerts/{id}/cancel` (a delete, by
> the subscriber only; one 404). Limiter `search_alert_subscribe` 10/h per user id, after CSRF and
> parsing. Migration `Version20261203204203` — **migrate before or with the code**. All 26 AC-27
> mutations (a)–(z) bit — (w) only by `BrowseParametersScanTest`'s scan; (a) only after a malformed
> part was tried **beside a good one** (alone, N-3's empty-criteria refusal hid it). 3216 tests.
> [ADR-0033](./docs/adr/0033-search-alerts-a-notification-context-criteria-as-surviving-browse-parameters-dormant-not-pruned.md)
> + ADR-0009/0012/0015/0019/0022/0023/0028 amendments.
> `search-alert-match` (2026-12-04, **passed `/verify` 2026-12-04 first time** — 2 MINORs answered in comments: `all()` hydrating every row before the per-alert isolation starts, and `AlertsNotNotified`'s `previous` sitting outside "ids only"; AC-27 hand-checks green with the real worker and Mailpit) — Phase 2 item 14 of 15: alerts fire. **`ListingPublished`'s first
> listener only enqueues** (`MatchAlertsOnListingPublished` → one `MatchSearchAlerts` on `async`;
> catches all, logs ids). **The outbox trigger fired on its own named example and was declined again**
> — in-process window, Sentry on enqueue failure, a lost notice is on `/browse` anyway (ADR-0034 d.2).
> The worker's `MatchSearchAlertsHandler` (tagged in `services.yaml`, no Symfony in Application) asks
> per alert, cheapest first: **N-10** own listing (0 statements) → **N-9** dormant
> (`droppedFrom(keptOf())`, before Search is asked) → **S-20** `SearchPort::hit()` = `matching()` +
> `AND l.id = :listing`, **exact text only, no fifth copy of "live"** → **N-11** `AlertNotices::once()`:
> `INSERT … ON CONFLICT DO NOTHING` into the unmapped `notification_alert_notice`, PK
> `(subscriber_id, listing_id)`, **then the mail, in one transaction** (atomic only while `async` is
> `doctrine://default`). Failures isolated, then one `AlertsNotNotified` (ids only) → Messenger
> retries. Mail via `Infrastructure/Identity/Integration/SubscribersForNotification` (no `Reply-To`,
> RFC 8058 `List-Unsubscribe` + `-Post`). **Unsubscribe link derived, never stored** — HMAC of the alert
> id under `kernel.secret` (`UnsubscribeLinks`); `GET` one button, reads nothing; `POST` deletes, no
> CSRF, 200; one 404. Migration `Version20261204120000` — **migrate before or with the code**. All 23
> AC-26 mutations bit; 3311 tests.
> [ADR-0034](./docs/adr/0034-search-alert-matching-enqueue-only-listener-one-fragment-one-notice-derived-unsubscribe.md)
> + ADR-0007/0009/0010/0019/0021/0023/0031/0033 amendments.
> `phase2-gate` (2026-12-06) — Phase 2 item 15, a **proof slice**: **latency gate MET** (box,
> `adc2ee2`, 10 000 live + **10 000 expired** via the seeder's new `--expired`: B1–B8 load p95
> 61–152 ms; expired rows are 87 % of what S-19 removes; **B7 is the watch item**, its text table keeps
> expired rows, so S-19's partial index would not help it). **Deliverability gate waived by the owner,
> not met** — Gmail inbox, a fresh Yahoo inbox Spam with every check aligned (a day-old domain's
> reputation); judged on real mail (AC-22, docs/infrastructure.md §*real-mail monitoring*). The gate
> found that **prod had never delivered a mail**: the box `.env` lacked `MAILER_DSN` and `DEFAULT_URI`
> (mailpit, `localhost` links) — `deploy.yml` now refuses that. Relay: Resend, sender
> `no-reply@notifications.muzbar.com` ([ADR-0035](./docs/adr/0035-transactional-mail-through-resend-over-smtp.md)).
> `muzbar:ops:mail-check <address>` queues the two production mails. Prod nginx now resolves php-fpm
> per request by the alias `muzbar-app` (a hand-recreated `app` had 502'd the site) and restarts on
> deploy. ADR-0010/0026/0031 amendments.
> **Phase 2 is complete.** **Phase 3 sliced 2026-12-07** into 11 slices ([roadmap](./docs/roadmap.md) §Phase 3):
> Directory → listing location + `search-near` → Billing (Stripe) → API; no `ROLE_BUSINESS` (ownership is the permission).
> `directory-provider-profile` (2026-12-07, **passed `/verify` 2026-12-07 in two iterations** — the MAJOR was
> an overtaken withdraw: `OptimisticLockException` uncaught there, a 500 + Sentry) — Phase 3 item 1 of 11, the **first code in `Directory`**,
> and the first context since Identity with **no cross-context port**: one aggregate,
> `ServiceProvider` (code) / "place" (UI), in `directory_service_provider`. `Listing`'s lifecycle
> (`Draft → Published ⇄ Withdrawn`) **copied, not shared — and publish has no gate**: every required
> field is required at birth. `GeoPoint` is two `double precision` columns behind a readonly
> embeddable (decimal-only regex, rounded to 6 dp, never `-0`, never nullable; no PostGIS). Phone and
> Telegram VOs and ADR-0029's **consent tick are copied** (D-8 shown ⇒ a handle; display by `CASE WHEN
> *_shown` in SQL), plus `WebsiteUrl` (http(s), ASCII, punycode). The tick spans two columns, so
> concurrent saves are guarded by a Doctrine **`version`** (D-13 → 409), not `SellerProfile`'s
> full-row `UPDATE` (which would write `status` back and silently republish). Cap of **10 places**
> per owner on a count, no lock (`ponytail:`). Owner pages under `/my-places` (anchored rule, 404 for
> someone else's), public `/places/{id}` (one 404, 1 statement, never `owner_id`). "Add Studio"
> overlay trigger. No event, no limiter, no `ROLE_BUSINESS`. All 27 AC-28 mutations bit; 3624 tests.
> [ADR-0036](./docs/adr/0036-directory-context-service-provider-copied-lifecycle-geopoint-two-doubles-tick-guarded-by-version.md)
> + ADR-0005/0009/0015/0029 amendments. **Migrate before or with the code** (`Version20261207183531`).
> `directory-rooms-equipment` (2026-12-09) — Phase 3 item 2 of 11: **ADR-0017's test a third time,
> and a third storage.** Rooms are **parts** of `ServiceProvider` (nothing points at a room, ≤ 20 per
> place) — the repo's **first inner entity with a local identity**: `Room` (`final readonly`) with a
> `RoomId`, because a JS-free edit form must name *which* room across requests and a position would
> silently mean another room after a second tab's remove. Stored as **`jsonb` on the place row**
> through `RoomListType`, the one encoder/decoder — not ADR-0020's table, which would be invisible to
> the `version`: the list is **replaced, never mutated**, so the same flush writes `rooms` and checks
> and bumps `version` (D-13 now covers rooms). D-15 (cap 20) and D-16 (names unique by `key()`) are
> decided on the aggregate's own state — **no lock, no index, no overshoot**. Equipment is free text
> (escaped `nl2br`). `Price`/`Currency` **copied** into Directory, unmirrored. Per-room pages under
> `/my-places/{id}/rooms` (`PlaceRoomsController`); the edit page and `/places/{id}` stay one
> statement. All 23 AC-31 mutations bit; 3815 tests. Migration `Version20261209194420` — **migrate before or with the code**.
> [ADR-0037](./docs/adr/0037-rooms-parts-of-service-provider-inner-entity-jsonb-guarded-by-version.md)
> + ADR-0017/0019/0020/0036 amendments.
> `directory-map` (2026-12-10, **passed `/verify` 2026-12-11 first time** — 5 MINORs fixed anyway, chiefly a tile cache keyed on the query string, so `?r=<random>` was a pass-through to OSM; AC-20 (1)–(9) hand-checked in Chromium, Umami's real tracker included) — Phase 3 item 3 of 11: **`/places`, the public directory, a list
> that becomes a map.** One route, one response, **one statement** (`DbalPlaces::published()`, named
> columns, `COUNT(*) OVER ()`, `status = 'published'` in SQL, never `owner_id`), one `places` limiter
> token (60/min per IP, before any statement). **The page is the component, a second time** (ADR-0028
> d.6): the lazy `places-map` controller re-requests `/places?kind=…&bbox=…` and swaps `<main>`; the
> **map lives outside `<main>`** so Leaflet survives every swap. The cards are the JS-free list; the
> pins are the cards' own `data-lat`/`data-lng`. **A read clamps, a write refuses:** `BoundingBox`
> (D-19/D-20) clamps a viewport to the planet — safe, because every stored `GeoPoint` lies inside it
> and the planet cannot narrow (S-12's rule, "a read must never hide a stored row", opposite mechanics).
> Bad `kind`/`bbox`/`page` are **dropped**, never refused. **No `MapPort`** — nothing inside calls a map
> vendor; the browser asks nginx. **Tiles: an nginx cache of OSM raster tiles that forwards no client
> header** (`proxy_pass_request_headers off`) — ADR-0003 d.4 stays true by construction. Pin picker
> split out as 3b. **Measured, not guessed:** 10 000 places, every case a seq scan in ≤ 7.8 ms — **no index, no migration**. All 23 AC-26 mutations bit; 3932 tests.
> [ADR-0038](./docs/adr/0038-directory-map-osm-raster-tiles-through-an-nginx-cache-places-is-the-component.md)
> + ADR-0003/0026/0027/0028/0036 amendments. **Owner, before deploy:** set `TILE_PROXY_CONTACT` in
> the box `.env` (deploy refuses it empty; docs/infrastructure.md §*Directory: map tiles*).
> `directory-pin-picker` (2026-12-11, **passed `/verify` 2026-12-11 first time** — 3 MINORs fixed anyway, chiefly the map's `keyboard: false`: a focusable map that only pans was a dead tab stop) — Phase 3 item 3b, **zero Domain/Application/PHP logic**: a
> lazy `pin-picker` Stimulus controller on the place form. **The map suggests; the form decides** — a
> click or a drag types `toFixed(6)` of a `wrap()`ped point into the two coordinate inputs and does
> nothing else (no fetch, no submit, no event); the POST stays the only write path and
> `GeoPoint::fromInput()` the only parser. Typed values move the pin on `change` only, judged by
> `GeoPoint`'s grammar **copied for display** (`PinPickerScanTest` reads the pattern from
> `GeoPoint.php`). Generic contract (two input targets, a hidden map target, a `default` value) so
> `listing-location` can mount it. Tile constants **copied** from `places_map_controller.js`
> (`ponytail:` extract at a third map). ADR-0038/0027 amendments.
> `listing-location` (2026-12-12) — Phase 3 item 4: **a private seller's pin is often their home, so
> the Domain cannot hold it.** `Listing\ValueObject\Location` snaps to a **0.05° grid** (≈ 5.6 km) in
> its only input constructor — range checked **before** the snap, `round()` never `floor()`, outer
> `round(…, 2)` and `+ 0.0` against float noise and `-0` — so the row, logs and page see an **area**
> (L-34). **Optional and whole** (L-35): none or both, half a pair refused, **never required** at
> publish (one line in `assertPublishable()` later, non-retroactive). `draft()`/`revise()` take
> `?Location` with no default and the commands' `latitude`/`longitude` have none — **revise
> replaces, blank clears, so edit pre-fills**. Grammar **copied** from `GeoPoint` under another name
> (`PinPickerScanTest` pins it). **Two nullable doubles + a hand-added CHECK**, not an embeddable
> (Doctrine hydrates a null one as an object of nulls; ADR-0007 amendment); no index, no backfill.
> Public page: `Area: 59.35, 18.05` as an **OSM link, zoom 12, no marker**, same one statement. The
> pin picker sits **inside the `ListingForm` Live Component**: `setPin` dispatches a bubbling `change`
> (under a `writing` flag `sync` ignores) and the map wrapper is `data-live-ignore` — no PHP change to
> the component. Gazetteer rejected (a town label can be derived on read later). All 18 (a)–(r)
> mutations bit; AC-20 hand-checked in Chromium.
> [ADR-0039](./docs/adr/0039-listing-location-a-grid-area-snapped-in-the-domain-optional-two-nullable-doubles.md)
> + ADR-0007/0019/0027/0038 amendments. **Migrate before or with the code** (`Version20261211214307`).
> `search-near` (2026-12-12) — Phase 3 item 5: **"within N km" on `/browse`, and the searcher's
> position gets the seller's treatment.** `Search\ValueObject\Near` (centre + radius) **copies**
> `Location`'s grammar, range check and snap (`NearMirrorTest`, 2 400 inputs) but **drops** where
> `Location` refuses (S-21); radii `RADII_KM = [10, 25, 50, 100, 250]`, anything else drops the whole
> filter. The browser snaps too, **before** writing the inputs (`locate`, `toFixed(2)`), so a precise
> fix never reaches a URL, a log or an alert. **S-22** is haversine in the **one fragment**, after
> price, never omitted — compared as `hav ≤ sin²(km/2R)`, **no `asin`/`acos`**, antimeridian free;
> `hit()` and alert matching get it with no code. `AlertCriteria` gains `near` (N-12) **last, absent
> when absent** — Q0's key literal unchanged; a forged radius is **Paused**. One Twig `carried` for every
> filter link. Seeder: ~80 % located via `crc32b` (never `mt_rand`), **B10** gating. No index, no
> migration (`ponytail:` latitude band). All mutations (a)–(t) bit; one survivor was dead code
> (removed). 4 201 tests. [ADR-0040](./docs/adr/0040-search-near-a-snapped-centre-and-a-fixed-radius-haversine-in-the-one-fragment.md)
> + ADR-0023/0026/0028/0033/0039 amendments. **Box B10 run (AC-24) PASS 2026-12-12**: B1–B8 + B10
> load p95 53–133 ms, B10 80 ms (a seq scan over all 21 500 rows); roadmap item 5 ticked.
> `editorial-articles` (2026-12-20, **passed `/verify` 2026-12-20 first time** — 2 MINORs fixed anyway: the spec now says `ArticleSlugTaken::in()` words the slug-taken message, and the form's frozen-slug help is pinned to `ArticleSlugFrozen::MESSAGE`) — Phase 3 item 5b, and a **fifth bounded context, `Editorial`, that
> is content, not commerce**: news, general articles, brand and model pages written by the admin in
> Markdown. **One aggregate with a `kind`** (`News | General | Brand | Model`, fixed at birth — half
> the URL and half the uniqueness key), not four: one concept filed in four sections. **No
> cross-context port, no event, no lock, no `version`, no limiter** (one admin; every save is a whole
> valid state). The lifecycle is `Listing`'s **copied a third time** (`Draft → Published ⇄
> Unpublished`, own `ArticleStatus`, no gate) with one new difference: **`published_at` is set by the
> first publish and never moves** (E-9) — here it is a public fact, the date on a news item and the
> order of `/news`. **Slugs are unique per kind (`UNIQUE (kind, slug)`, every status), refused never
> suffixed, and frozen once ever published** (E-10 keys on `publishedAt`, not the status — an
> unpublished URL may already be linked), so no redirect table. Pre-check for the clean 422; the index
> is the guarantee, and a lost race re-renders through `DbalArticles` (the EM is closed). Only drafts
> may be hard-deleted (E-11, `assertDeletable()` — deletion here has a rule). **Markdown is rendered
> in Infrastructure, on read** (`league/commonmark` 2.10.15, core only): E-13 — *what HTML may reach a
> browser* — is a presentation rule with no Domain port; one Twig filter, `article_markdown`, is the
> only `is_safe` output under `templates/editorial/` (`html_input: strip`, no unsafe links, images as
> alt text, `rel="noopener"` on foreign hosts only). Public `/{news|articles|brands|models}[/{slug}]`:
> one statement each, `status = 'published'` in SQL, one 404 for draft/unpublished/unknown/wrong-kind/
> malformed — admins too; a non-canonical slug is a 404 with **no** statement. Indexable (meta
> description, `og:*`, canonical), Umami on, one "News" nav link. Admin under `/admin/articles`
> (ADR-0005's two locks), preview of the stored row through the public partial. All 27 AC-33
> mutations bit — two first-pass survivors were test flaws, not code gaps. 4410 tests.
> [ADR-0041](./docs/adr/0041-editorial-context-one-article-with-a-kind-frozen-first-published-date-and-slug-markdown-in-infrastructure.md) + ADR-0006/0036 amendments.
> **Migrate before or with the code** (`Version20261220193949`).
> `admin-styles` (2026-12-21) — the deferred admin half of ADR-0006: **Tailwind v4** via
> `symfonycasts/tailwind-bundle`, `assets/styles/admin.css` (palette from `tokens.css`, sources = admin
> template dirs only, elements styled in `@layer base` so no admin template changed). `admin/layout.html.twig`
> is now **its own document** — never extends `base.html.twig` — with a left menu (Categories; Articles +
> one link per `ArticleKind`) and "View site"/"Sign out". `/admin` redirects to Categories. The image
> builds and `ls`-asserts `admin-*.css`. ADR-0006 amendment.
> `admin-moderation` (2026-12-21, **passed `/verify` 2026-12-21 first time** — 4 MINORs fixed anyway, chiefly a test for an overtaken place *reinstate* (only take-down's catch was exercised) and a rollback note that said `taken_down` rows still hydrate — they 500 under the old enum) — admin pages for **places** (all + one per `ProviderKind`) and
> **listings**: browse (1 statement, filters dropped never refused), inspect, **take down**, reinstate.
> **Relationship permission lives in the model, role permission at the edge:** `takeDown()`/`reinstate()`
> take no user id; `ROLE_ADMIN` is ADR-0005's two locks. **`TakenDown` is a fourth status the owner
> cannot leave** (L-36…L-38 / D-23…D-25, copied): owner `publish()` refuses (422), owner `withdraw()` is a
> no-op, edits allowed. **A moderator never makes anything public** — reinstate → `Withdrawn`.
> `taken_down_at` = *when*, kept by reinstate; no *who*, event, mail or reason. The listing write is a
> **claim** (`saveModeration()`, CAS on the loaded status), never `save()`; the place write a flush under
> the `version` (409-race → flash). Admin reads select `owner_id`/`seller_id` as **ids only**; the admin
> place page shows only **ticked** handles. Slice 1 of 3 (`admin-users`, `identity-erasure` planned).
> [ADR-0042](./docs/adr/0042-moderation-a-roles-act-beside-ownerships-a-taken-down-state-a-moderator-never-makes-anything-public.md)
> + ADR-0005/0006/0019/0021/0036 amendments. **Migrate before or with the code** (`Version20261221120000`).
> `admin-users` (2026-12-22, **passed `/verify` 2026-12-22 in two iterations** — the MAJOR was the account page's
> pasteable `grant-role` line carrying the stored email, which may hold `$(…)`/backticks; now `<email>`) — admin slice 2 of 3:
> `/admin/users` (list + `q` email search, one statement, `ILIKE … ESCAPE` with `%`/`_`/`\` escaped in PHP; `q` with
> `\p{Cc}`/invalid UTF-8/> 180 chars dropped), show (1 statement, **has-password / has-Google as booleans in SQL — the
> hash and `oauth_identities` never selected**), create (email only → `User::registerByAdmin()`: **no credential,
> unverified** — **I-30**; **I-27 narrowed** to every *other* creation path; `UserRegistered` → the ordinary
> verification mail; ignores `REGISTRATION_OPEN`), and two POSTs: verify-email (break-glass, from the web) and
> send-password-link (the reset handler called directly — **not** the public per-IP limiter; I-21 still caps 3/h).
> **Roles stay console-only** (Q1). `passwordDiscarded` is now `hasPassword()` at link time. The three admin
> pagers are one partial, `admin/_pager.html.twig`. Moderation show pages link owner/seller ids to the account.
> No migration. [ADR-0043](./docs/adr/0043-account-administration-on-the-web-roles-stay-on-the-console-an-account-may-be-born-without-a-credential.md)
> + ADR-0005/0014 amendments.
> `identity-erasure` (2026-12-22, **passed `/verify` 2026-12-22 in two iterations** — the MAJOR was queued/`failed`
> `MatchSearchAlerts` keeping the erased seller's id) — admin slice 3 of 3: "Delete account" on the account page
> (typed email, CSRF; **I-31** refuses an account holding `ROLE_ADMIN`). Identity's port **`PersonalDataHolder`**
> has three adapters (`Listing`/`Directory`/`NotificationPersonalData`, collected by tag), each deleting only its own
> tables with SQL; **no shared transaction, the account row last**, so a retry finishes. `QueuedMail` finds queued
> **and `failed`** mail by serialised content (recipient, `Reply-To`, enquiry id), and other queued messages by the person's id. No event, mail, record or log.
> `ErasureCompletenessTest` scans every table and fails on an unclassified one. No migration. All 20 mutations bit; 4603 tests.
> [ADR-0044](./docs/adr/0044-erasure-identity-orchestrates-each-context-deletes-what-it-holds-the-account-row-last.md)
> + ADR-0009/0010/0012/0019 amendments.
> `admin-delete-listing` (2026-12-25) — "Delete listing" on the admin listing page: **any status, for good**, title
> typed as confirmation (runs of spaces compared as one). No aggregate method and no ADR of its own (ADR-0012: nothing
> refuses it). `ListingRepository::remove()` locks the row, then deletes waiting messages by listing id, enquiries,
> values, listing. **`save()` now throws `ListingNotFound` for a listing deleted since it was loaded.** No migration.
> 11 of 12 mutations bit; (b) is equivalent (the transaction undoes it). ADR-0042/0044 amendments.
> `gear-reference` S1+S2 (2026-12-25) — a curated **brand → model list** in `Editorial` (`GearBrand`, `GearModel`;
> `/admin/gear`, `muzbar:editorial:import-gear`), joined to listings **by name on read, never stored**: one PHP key,
> `MatchKey`. Choosing a Brand morphs the listing form and Model gets a native `<datalist>`; any text still saves.
> **S3** (2026-12-25): `Article` gains **`Subjects`** (≤ 20 brands + 20 models, ids in `jsonb`, parts not an aggregate);
> the "About" field (`Brand > Model` per line); a listing page shows ≤ 5 articles and an article page ≤ 6 live
> listings, **model matches first, brand only when there are none**. Gear an article is about cannot be deleted.
> [ADR-0045](./docs/adr/0045-gear-reference-a-curated-brand-and-model-list-in-editorial-matched-by-name-on-read.md)
> + ADR-0017/0019/0021/0027/0031/0041 amendments. **Migrate before the code** (`Version20261225150000`, `Version20261225200000`).
> One Phase 0 item still carries over — the Claude Code hooks from
> [docs/tooling.md](./docs/tooling.md). Not covered by Sentry, by design: crash loops and pre-boot
> failures (owned by the deploy's image + stays-up checks and `jobs.messenger.stale`).

## Architecture — non-negotiable

DDD + Hexagonal (Ports & Adapters). App code lives under `src/src/` (Symfony root is `src/`) in three
layers with strictly ordered dependencies:

| Layer | May import | Must NOT import |
|---|---|---|
| `Domain` | nothing external | Symfony, Doctrine, any framework/vendor |
| `Application` | `Domain` | `Infrastructure`, Doctrine, controllers |
| `Infrastructure` | `Domain` + `Application` + Symfony/Doctrine | — |

Enforced by **Deptrac** in CI — via a catch-all `Vendor` layer (anything not under `App\`, minus real
PHP/SPL built-ins) granted only to `Infrastructure`, so *every* vendor is caught rather than a list of
named ones, plus the `use` emitter so a bare unused import counts. Repository/`*Port` interfaces live in `Domain/<Context>/Port/`;
adapters live in `Infrastructure/`. Bounded contexts: `Catalog`, `Listing`, `Directory`, `Identity`,
`Billing`, `Notification`, `Search` — see Constitution §4.

Canonical order to add a feature: **Domain** (entity/aggregate, value objects, domain events, port) →
**Application** (command/query + handler) → **Infrastructure** (Doctrine adapter, controller/Live
Component, DI wiring).

**Persistence conventions** ([ADR-0007](./docs/adr/0007-persistence-conventions-for-domain-aggregates.md)) —
established by the first slice, inherited by every context:

- Doctrine mapping is **XML, one file per aggregate**, at
  `src/Infrastructure/<Context>/Persistence/Doctrine/mapping/<Aggregate>.orm.xml`, with one
  `doctrine.orm.mappings` block per context. **Never ORM attributes on a Domain class** — that is a
  `use Doctrine\...` in `Domain/` and Deptrac fails the build. There is no `src/Entity/`.
- Value objects map through **custom DBAL types** (`Infrastructure/<Context>/Persistence/Doctrine/Type/`,
  registered under `doctrine.dbal.types` as `<context>_<concept>`), not embeddables.
- **Tables are `<context>_<aggregate>`, singular** (`identity_user`), with every table and column name
  spelled out explicitly in the XML rather than derived by the naming strategy.
- **Column types are chosen, not inherited from driver defaults.** JSON columns are **`jsonb`** — extend
  `Doctrine\DBAL\Types\JsonbType`, never `JsonType` (whose PostgreSQL default is textual `json`) and
  never the deprecated `jsonb` column option. Timestamps are **whole-second**: `datetimetz_immutable`
  discards microseconds at the *type*, so `Clock` mandates whole seconds and `SystemClock` truncates at
  the source. Any hand-written `Clock` test double must honour that too.
- Identity is **application-assigned UUIDv7** minted by `Repository::nextIdentity()`, mapped with
  `<generator strategy="NONE"/>`. Adapters implement the port and do **not** extend
  `ServiceEntityRepository`.

**References between aggregates** ([ADR-0009](./docs/adr/0009-email-verification-tokens-modelled-in-the-domain.md)) —
established by the second slice, inherited by every context:

- An aggregate holds another's **id value object, never the object** (`UserId`, not `User`). The
  mapping is a plain typed column, **never a `<many-to-one>`**: an association hands anyone holding
  one root the power to mutate another, and lets Doctrine's cascades decide transactional semantics.
- **No database foreign key between aggregates.** Referential integrity across roots is the
  application's job, and an FK the mapping does not know about is diffed as unwanted on every
  `make migration.make` — deleted and re-added forever. The cost is possible orphan rows; the
  pruning job and the GDPR-erasure design own that.
- Two aggregates changing in one use case means **two saves in a deliberate order**. Pick the order
  whose crash window is benign, and write down why at the call site. **This rule has now produced two
  opposite answers, which is the evidence that it is a rule and not a habit**: verification saves
  user-first (a surviving token is inert once the account is verified), reset saves *request-first*
  (a surviving token is another chance to set a password —
  [ADR-0011](./docs/adr/0011-password-reset-challenges-modelled-in-the-domain.md) decision 5). Both
  call sites name the other one, so a reader who spots the contradiction finds the reason instead of
  "aligning" them. A third answer, for **many** aggregates in one transaction (ADR-0017 decision 8):
  **the attribute row is the commit point** — written **last** on define (options first), removed
  **first** on delete (then the options swept). The only leftover a split transaction could leave is
  an orphan option, which is inert; the reverse could leave a choice with zero options (C-18).

**Deleting rows** ([ADR-0012](./docs/adr/0012-challenge-retention-and-recurring-background-work.md)) —
established by the fourth slice, which shipped the repository's **first `DELETE`**:

- **An aggregate governs its state transitions, not its own non-existence.** That is what licences a
  set-based `DELETE` behind a port method here while ADR-0011 decision 4 refused a bulk `UPDATE` next
  door: `invalidate()` is a transition with an invariant to protect, so a bulk update bypasses a
  guard; deletion has no post-condition, no invariant a non-existent object can violate and no method
  it could refuse, so it bypasses nothing. The general rule: **put in the Domain the part that can be
  wrong.** Here that is the *selection* — a constant and a pure static on each aggregate — and it is
  exactly what stayed there. A bulk operation is illegitimate when it bypasses a rule and legitimate
  when there is no rule to bypass.
- **The prune predicate is `expires_at` and nothing else** — never `redeemed_at`, `invalidated_at`,
  `email_verified_at` or `password_changed_at`, in any layer. The two challenge tables *disagree
  about what "dead" means*, deliberately, so a "dead" predicate would be the rejected `Challenge`
  base class re-derived in SQL where no unit test can reach it. `expires_at` is the one column both
  define identically and a ceiling on every other reason a row is finished.
- **The two retention windows are inverted relative to the lifetimes and that is the design**:
  verification keeps rows **7 days** after a **24-hour** link, reset keeps them **30 days** after a
  **one-hour** link. Retention measures the question a row answers *after* it stops working. Each
  constant's docblock names its twin and gives the reason, and a unit test fails loudly if anyone
  "aligns" them.
- **A dedicated Monolog channel is not enough on its own.** `prod` and `test` route through a
  `fingers_crossed` handler that buffers anything below ERROR and discards it, so an INFO line on a
  new channel is silently dropped unless the channel gets its **own** handler *and* is excluded from
  `main`. The `pruning` channel does both. Verified empirically: without them a green run wrote zero
  bytes to stderr.
- **Two more Redis keys survive DAMA** — `identity:challenge_pruning:lock` and `:last_run`. Use the
  `ClearsPruningState` trait; `ClearsRateLimiters` cannot help, because these are raw Predis keys
  rather than entries in the `cache.rate_limiter` pool. A leftover **lock** is the dangerous one: the
  command then does nothing, logs `skipped: lock_held` and **exits 0**, so a test asserting a
  successful run passes against a run that never happened.
- An **elapsed interval is not an instant**: the `Clock` port is whole-second by contract, so a
  duration is measured with `hrtime(true)`. `Clock` remains the only source of "now" for anything the
  Domain sees.

**Invariants that span many instances** ([ADR-0016](./docs/adr/0016-category-tree-per-node-aggregates-under-one-tree-lock.md)) —
established by `catalog-category-tree`, inherited by every context:

- **The aggregate decides, on facts passed in; the lock makes the facts true; a unique index is the
  backstop where one exists.** `Category::moveUnder(Lineage, int $subtreeHeight)` owns C-4/C-5 as pure
  logic; the handler reads the facts through the port; `CategoryTreeLock::exclusively()` wraps the
  reads *and* the save so no concurrent write can make them stale (write skew). **Every** Catalog
  write — **attributes and options included** — runs under `CategoryTreeLock`; a new handler needs it
  too, and the recording-double test (`CategoryTreeLockTest`) extended to prove it. C-18 ("never the
  last option") has **no index at all**: the lock is the whole guarantee.
- **A part with its own references or an unbounded count is its own aggregate** (ADR-0017). Options
  were a `jsonb` list inside `Attribute` in the first draft (the `User`/`OAuthIdentity` shape); they
  left because a Brand list has thousands of entries and listings will point at options by id. Its
  set-rules then become cross-instance invariants: **aggregate decides on facts, lock, index**. The
  parent stays the factory (`Attribute::newOption()`); `AttributeOption::create()` is public only
  because PHP has no package visibility — it is `@internal`, and a reviewer must catch a direct call.
- **Delete guards accrete in `DeleteCategoryHandler`**, under the lock, in order: C-7 (children),
  then C-13 (defines attributes → `CategoryHasAttributes`). Every future thing that hangs off a
  category (listings, saved searches) adds its guard there, never a cascade.
- **Persist `CategoryId`, never a slug or path.** Slugs and paths change on rename and move; the id
  never does. Depth, path and lineage are derived, never stored.
- **C-21 has three doors — define, recode, move — and no index** (ADR-0018). A code is unique along
  every branch (ancestors + descendants; siblings may share). **Any new write that changes an
  attribute code or a category's parent** (an import, a "merge categories" tool) must read the branch
  codes (`lineageOf()->ids()` + `descendantsOf()` → `codesDefinedOn()`) **under the lock** and hand
  them to the aggregate, and get a `CategoryTreeLockTest` case. Nothing else will catch a fourth door.
  The move is also the **second accretion point** (after `DeleteCategoryHandler`): Listing's move
  guard (C-24) sits in `EditCategoryHandler`, beside C-21. **Restore is not a fourth door only because
  archived names stay reserved** (C-29) — see the archive footguns.
- **The effective schema is derived, never stored** (C-22). Its only computation today is
  `DbalAttributeSchema::effectiveFor()` (one bounded recursive query). No schema cache, no
  `category_attribute` table, no `jsonb` copy: a define on a parent and a move each stay one row.
- **`AttributeFactory` bypasses C-21** — it hands every constructor `AttributeCodes::none()`. A test
  that needs a lawful tree must build it in an order that respects C-21, or the factory hides the
  refusal it is testing. Its **default category does not exist** (no FK): any recode now reads that
  category's lineage and throws `CategoryNotFound`, and the edit page's "Changes apply to …" sentence
  silently disappears (it looks the name up tolerantly). Build with `->inCategory($category)` whenever
  the category matters.

**Cross-context dependencies** ([ADR-0019](./docs/adr/0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md)) —
established by `listing-draft`, inherited by every context:

- **A context states a need of another as its own port, in its own words**: Listing's
  `Port/Categories` (`statusOf()`, `holdSteady()`), Catalog's `Port/CategoryUsage` (`hasListings()`).
  Foreign ids are local copies (`SellerId`, Listing's `CategoryId`) — never import another context's
  VO. Neither Domain nor Application crosses; `ListingIsolationTest`/`CatalogIsolationTest` prove it.
- **The adapter lives with the data's owner**: `CategoriesForListing` in
  `Infrastructure/Catalog/Integration/` (reads `catalog_category`), `ListingCategoryUsage` in
  `Infrastructure/Listing/Integration/` (reads `listing_listing`). A table name appears only in its
  own context's Infrastructure, so a schema change stays in one directory.
- **The tree lock has a shared mode**: `PostgresCategoryTreeLock::sharedly()`, reached by Listing as
  `Categories::holdSteady()`. Shared conflicts with exclusive only, so sellers never queue behind
  each other. **Watch item:** every new write that files a listing (an import, a bulk re-file, the
  wizard) goes through `holdSteady()`; every new Catalog write that can turn a leaf into a branch
  reads `CategoryUsage::hasListings()` under `exclusively()`, and gets a `CategoryTreeLockTest` case.
- **`Categories::schemaOf()` is the effective schema in Listing's words** (ids, kinds, option ids,
  bounds — no labels): a **fact, true only inside `holdSteady()`**, never stored. The edit *form* is
  built from Catalog's admin read model (`effectiveFor()` + `optionsFor()`) instead — a UI crossing
  like `DbalCategoryOutline`; the POST re-reads the fact under the lock and a drift only refuses.
- **`AttributeUsage` is Catalog's second port into Listing** (`isInUse()`, `isOptionInUse()`, adapter
  `ListingAttributeUsage`). It backs C-25 (attribute delete) and C-26 (option remove, after C-18) —
  which now guard **hard** delete only (Archive is the in-use path, ADR-0022) and count **every**
  stored value, dormant included: the rule is "every value names a row that exists". **C-27 is
  retired** with `CategoryUsage::hasAttributeValues()` (deleted): a move with values is allowed, and
  the move order is C-4 → C-5 → C-21 → C-24. **Watch items:** values are written only inside
  `holdSteady()`, after `schemaOf()`; any new Catalog write that hard-deletes an attribute or option
  reads the matching usage under `exclusively()` and gets a `CategoryTreeLockTest` case.
- **`ListingFactory` bypasses L-2** — it hands `draft()` `CategoryStatus::Leaf`, and its default
  category does not exist. Build with `->inCategory($leaf)`, in an order that keeps it on a leaf.
  **`withValues()` also skips L-9's "in force" half** — it builds the schema from the attributes it
  is given, not the category's lineage, so a fixture can hold a value no seller could enter.
  **`ListingFactory::published()` / `->withdrawn()` go through the aggregate** (`publish()` against
  a schema built from the category's real lineage, `required` included, then `withdraw()`), save
  through the repository **and release the events** — nobody dispatches them, so a leftover would
  surface later as a phantom. L-13 applies: give `withValues()` every required attribute, or the
  fixture throws. L-2 is still bypassed (`publish()` is handed `Leaf`).
- **Catalog's guards are status-blind, on purpose** (ADR-0021 d.9): C-23…C-26 count listings of
  **every** status. A withdrawn listing can be published again and a draft can be published, so both
  must stay on a leaf with values that mean something. **Never add a `status` filter to
  `ListingCategoryUsage`/`ListingAttributeUsage`** — mutation (m) and `StatusBlindGuardsTest` bite.
- **The public listing page is the fifth crossing** — a UI read of Catalog's read model
  (`DbalCategoryOutline`, `effectiveFor()`, and `DbalAttributeSchema::optionLabels()`, which loads
  only the stored option ids — never `optionsFor()`, a 5 000-entry Brand list to label one value).
  3 queries without values, ≤ 5 with, ≤ 6 when a Brand is shown (its articles, ADR-0045).
- **`ListingIsolationTest` admits `App\Domain\Shared`** (`RecordsEvents`, `DomainEvent`, `Clock`,
  `DomainEventDispatcher`) — the shared kernel is not a bounded context. Widened by the first Listing
  event; listing-publish's AC-7 ("unchanged") was wrong in that one respect. Admit nothing else.
- **Money is integer minor units, never a float** — `Price::fromDecimal(string, Currency)` parses
  with string and integer arithmetic; `PriceTest` scans the source for `float`. Never `MoneyType`.

**Search is a read-only projection** ([ADR-0023](./docs/adr/0023-search-is-a-read-only-projection-over-catalog-and-listing-tables.md)) —
established by `search-browse`:

- **`Infrastructure/Search/` may read any context's tables and writes none** — the one exception to
  ADR-0019 d.4. `SearchIsolationTest` fails on a write keyword, `seller_id`, or a select-star there
  (`SELECT l.*` reads `seller_id` without naming it — mutation (l) survived until that scan existed);
  `ListingIsolationTest`'s table scans admit that directory and no other. No Search table, no
  migration: a Search-owned table is a new ADR.
- **Watch item — the coupling breaks at runtime, not compile time.** A column rename or meaning change
  in `listing_listing`, `listing_attribute_value`, `catalog_category`, `catalog_attribute` or
  `catalog_attribute_option`, and **every new "not public" predicate** (`listing-expiry`'s), must grep
  `Infrastructure/Search/` and go into `PostgresSearch`'s **one matching fragment** — S-1/S-2/S-6 have
  exactly one definition there. `BrowseListingsTest` (the lifted fixture) is what fails.
- **No lock, no transaction on reads** (D6) — each statement reads its own snapshot; a stale count for
  one page view is accepted. Never wrap a Search read in `holdSteady()`.
- **Never use `InputBag`'s typed getters on public query strings.** `$request->query->all('f')` throws
  `BadRequestException` (400) when `f` is a string; `get()`/`getInt()` throw on arrays. `BrowseController`
  reads `$request->query->all()` once and normalises shapes; the Domain decides meaning. Mutation (m).
- **A malformed or non-string `category` is the same 404 as an unknown one** — handed to the handler
  as `''` so one `catch` builds every 404, and no Search statement runs. A route `requirements` regex
  cannot help: it does not apply to query parameters.
- **The `EXPLAIN` test must `ANALYZE` its tables inside DAMA.** With seq scans off, the pkey and
  `idx_listing_attribute_value_option` tie on a dozen rows; once autovacuum has seen earlier tests'
  rolled-back rows the planner flips to a full pkey scan and the test fails on every run, while a
  fresh test DB passes. `SearchIndexUsageTest` pins its statistics; the deleted phase1-gate copy was
  green by luck.
- **`QueryRecordingStatement` records bound values** (`uninstallWithValues()`): DBAL 4's PDO driver
  binds every value through `bindValue()` with 1-based positions. The EXPLAIN replays the adapter's
  own statements with them — no production code is shaped for the test.
- **S-12 — never clamp a range to `NumberRules` on a read** (no rules clause, no HTML `min`/`max` on
  the range inputs). Bounds bite on writes only (ADR-0021); a read clamp would hide stored values the
  moment an admin narrows them. Mutation (m).
- **Number stats ride the count statement — never `GROUP BY value_int`** (that yields one row per
  value, not per attribute; mutation t). The filter keeps `v.value_int IS NOT NULL` beside the option
  and boolean arms (mutation n).
- **No casts on bounds.** `value_int` and `price_amount` are `bigint`; pdo_pgsql sends
  `ParameterType::INTEGER` untyped, so the column decides. A `::int` breaks above 2^31 (mutation i).
- **Blank = absent, not zero.** A JS-free form submits every empty `r[…][min|max]`; `FilterRequest`
  drops `''` (mutation q). Never `all('r')`/`all('price')` — the `InputBag` footgun again (mutation p).
- **Price is one currency, and lives in the one fragment** — `$omit` never skips it, so it filters every
  count (mutation s). Bounds without a valid currency are dropped whole (ADR-0024).
- **Two `Currency` enums: add a currency to both.** Search's `Domain/Search/ValueObject/Currency`
  mirrors Listing's; `CurrencyMirrorTest` pins cases **and** `minorUnits()` (an exponent drift is a
  ×100 bug). The allow-list is `USD`/`EUR`/`SEK`. **Removing a code is a data question**: a stored row
  naming it no longer hydrates (500 on `/browse` too) — run a pre-deploy row check, like `UAH`'s.
- **The text index is a trigger, and the trigger names `title` and `description`** (ADR-0025). A
  rename or type change of either column must redefine `search_listing_text_sync()` **in the same
  migration** — otherwise every listing write fails at runtime, not at the rename. Doctrine will not
  help: the table, both functions and the trigger are invisible to `schema:validate` and
  `migration.make`; `SearchTextSchemaTest` (AC-6) is their only shape guard.
- **Never `to_tsquery`, `plainto_tsquery` or `unaccent` in `Infrastructure/Search`** — only
  `search_tsquery()` and `search_fold()` (a `SearchIsolationTest` scan). `unaccent` maps letters
  (`ʼ`, `ː`) to tsquery syntax *after* any PHP sanitizer has run, so `to_tsquery` on anything
  user-derived is a 500. **PHP never folds or lower-cases** — that would be a second mangling.
- **Never `SET pg_trgm.*` per request** — it leaks into every later statement on that request's connection. Tuning is `ALTER
  DATABASE … SET`, `search-benchmark`'s call.
- **Rebuild = `UPDATE listing_listing SET title = title`** (the backfill is the write path). Run it
  after a PostgreSQL major upgrade or any change to the fold or configuration.
- **A raw `UPDATE` of `description` alone must refresh the text** — the trigger is `UPDATE OF title,
  description`; handler tests cannot tell (every revise lists `title`), so `SearchTextSyncTest` does
  it with raw SQL (mutation m).
- **The text EXPLAINs need `enable_indexscan = off`** on top of seq scans off: on a fresh
  `muzbar_test` the planner picks a full `search_listing_text_pkey` scan for both legs. That proves
  usability only; choice on real volume is `search-benchmark`'s.

**The benchmark** ([ADR-0026](./docs/adr/0026-search-latency-proven-on-a-seeded-benchmark-database-on-the-box.md);
runbook docs/infrastructure.md §*Search: latency benchmark*):

- **Never seed or bench `muzbar`.** The seeder refuses any database not named `*_bench`/`*_test<n>`
  and a non-empty one; `app-bench`'s `DATABASE_URL` is hard-wired to `muzbar_bench`. **Never
  `$B down`** with the bench override (it stops production) and never a bare `docker compose up`
  while `MUZBAR_IMAGE` is exported (it moves production to that image). Drop `muzbar_bench` after.
- **Seed only through `app-bench` (prod, debug off)** — under a debug kernel Doctrine's
  `BacktraceDebugDataHolder` keeps every statement and runs out of memory.
- **`auto_explain` is set per database and its duration is execution only.** Planning is invisible
  to it, and pdo_pgsql plans unnamed statements at **bind** — so a page with many `EXISTS` legs can
  look fast in every plan and still take 1.5 s. Measure with `log_min_duration_statement = 0`.
  `auto_explain` needs a superuser; `ALTER DATABASE muzbar_bench … RESET ALL` before the load pass.
- **Service time first.** Load p95 ≫ 1-client p95 is a queue, not a query. On the 4-core box the
  queue is the CPU: the stock `pm.max_children = 5` already saturates it, and 12 children were
  slower. Don't "fix" the pool without re-measuring on more cores.
- **`/browse` is rate-limited** (`browse`, 30/min per IP, `BROWSE_RATE_LIMIT`). The test env and
  `app-bench` raise it to 1 000 000 — the suite and k6 are each one IP. A test that wants the 429
  exhausts the bucket through `limiter.browse` (`BrowseRateLimitTest`), with `ClearsRateLimiters`.
- **A `createClient(['debug' => false])` test keeps a stale container.** Without debug the kernel
  never checks freshness, so after a constructor change it reuses `var/cache/test` and every request
  is a 500 (`ArgumentCountError`). `cache:clear --env=test`. CI builds fresh, so only a dev box sees it.

**Structurally identical aggregates still do not share a base class.** `PasswordResetRequest` is ~80%
the same file as `EmailVerificationRequest` and shares no supertype with it. They share a *shape*,
not *behaviour*, and they differ on **four** rules — replay refused vs absorbed, reissue invalidating
vs not, the GET mutating vs burning, and the save order. Any guess a base class made on those would
be right for one subclass and a latent security bug in the other. **Every one of the four carries a
comment at its call site saying *why* it is inverted**, and that rule generalises: when a new file
deliberately contradicts an existing one, the contradiction is the thing that needs the comment.

**Shared code is a trait; a shared type is a decision** (ADR-0009, 2026-11-21 amendment). A new id
value object is `final readonly class XId { use UuidIdShape; private static function
malformed(string $value): InvalidXId { return InvalidXId::malformed($value); } }`, with its own
exception in its own context — **never a copy, never a base class** (a base's `self` is the base, so
`XId::equals(UserId)` would quietly return `false`). Add it to `UuidIdShapeTest`'s ring.

**Domain events** ([ADR-0008](./docs/adr/0008-domain-events-recorded-on-the-aggregate.md)): the
aggregate `recordThat()`s via the `RecordsEvents` trait and never dispatches; the Application handler
calls `$this->events->dispatch(...$aggregate->releaseEvents())` **after** a successful `save()`.
`releaseEvents()` empties the buffer. Events carry value objects, never the aggregate — and **never a
secret**: a token inside an event is a token in every listener, every log line and every queue row.

## Commands

All application commands run inside the Docker `app` container. (Makefile targets wrap these — run
`make help`.)

```bash
# Start the full stack (dev: Xdebug, live mount, Mailpit, 127.0.0.1-bound ports)
make up.dev            # docker compose -f docker-compose.yml -f docker-compose.dev.yml up -d

# Production mode (no override file — never auto-loaded)
make up.prod

# Symfony console
make console cmd="..."         # docker compose exec app php bin/console ...

# Doctrine
make migrate                   # doctrine:migrations:migrate
make migration.make            # make:migration
make db.dump                   # pg_dump -Fc to backups/

# Quality gates (also run in CI)
make cs                        # php-cs-fixer
make stan                      # phpstan max
make deptrac                   # layer boundary check (--fail-on-uncovered: an unclassified
                               #   dependency fails the build instead of being silently allowed)
make test.db                   # create + migrate muzbar_test (run automatically by `make test`)
make sass                      # compile public.scss into var/sass/ (run automatically by `make test`)
make sass.watch                # recompile on save while styling (foreground)
make tailwind                  # compile admin.css (Tailwind) into var/tailwind/ — admin pages 500 without it (run by `make test`)
make tailwind.watch            # recompile admin.css on save (foreground)
make test                      # phpunit  (opts: filter=, file=)
make check                     # cs + stan + deptrac + test — run before every commit

# Identity operations
make console cmd="muzbar:identity:verify-email <email>"   # break-glass: mark an email verified,
                                                          #   bypassing the token flow entirely
make console cmd="muzbar:identity:grant-role <email> ROLE_ADMIN"           # the only way to make an admin
#   ↑ before granting a SECOND admin: add `taken_down_by` to moderation first (ADR-0042 D4)
make console cmd="muzbar:identity:grant-role <email> ROLE_ADMIN --revoke"  # bites on their next request
# Category import (Catalog): adds a reviewed tree from a CSV (`legacy_id`,`parent_id`,`name`,`slug`,`action`);
#   same parent + slug = same category; the whole file or nothing; --dry-run is the real run rolled back
make console cmd="muzbar:catalog:import-categories /tmp/categories.csv --dry-run"
# Brand import (Catalog): defines/extends the optional `brand` choice on a ROOT category from a reviewed CSV
#   (columns `label`,`action`); safe to re-run, only adds. The file must be inside the container (docker cp).
make console cmd="muzbar:catalog:import-brands instruments /tmp/brands.csv --dry-run"
# Gear list import (Editorial): brands and models from a reviewed CSV (`brand`,`model`,`action`); whole file or nothing
make console cmd="muzbar:editorial:import-gear /tmp/gear-reference.csv --dry-run"
# Challenge pruning — cron line (`17 * * * *`) is documented but NOT YET INSTALLED: deferred to the
#   end of the roadmap (2026-08-02). Run by hand until then. See docs/infrastructure.md's runbook.
make console cmd="muzbar:identity:prune-challenges --dry-run"    # report only; deletes nothing
make console cmd="muzbar:identity:prune-challenges --limit=100"  # a small, explicit bite
make console cmd="muzbar:identity:prune-challenges"              # a full run; exit 0 even if truncated
# Renewal reminders — run hourly at :23 UTC by Symfony Scheduler inside messenger-worker (ADR-0032)
make console cmd="muzbar:listing:remind-renewals --limit=50"     # a hand run is the same code
curl -s localhost:8080/health/ready | jq .jobs.challenge_pruning  # the backlog — the signal to trust
# Seller-contact spam reports (read-only, ids only — map a buyer_id to an account with dbal:run-sql)
make console cmd="muzbar:listing:spam-reports --limit=50"
# Pre-launch "notify me" list (coming-soon stub at `/`, temporary — unmapped raw-DBAL table)
make console cmd="dbal:run-sql 'SELECT email, locale, created_at FROM prelaunch_signup ORDER BY created_at'"
# Mail & queue (dev)
open http://localhost:8025                                # Mailpit — every dev mail lands here
make console cmd="messenger:failed:show"                  # the failure transport nobody looks at
make console cmd="messenger:failed:retry"
# Google sign-in — GOOGLE_CLIENT_ID / GOOGLE_CLIENT_SECRET (box .env; dev: src/.env.local). Empty = off:
#   /connect/google logs one error and bounces to /login. Runbook: docs/infrastructure.md §Google sign-in
curl -sI localhost:8080/connect/google | grep -i ^location   # expect code_challenge_method=S256, scope=openid email
# Error tracking — run in BOTH containers after setting SENTRY_DSN; exits 1 when the DSN is empty
make console cmd="muzbar:ops:sentry-check"                # then the same via `docker compose exec messenger-worker`
```

**Async mail** ([ADR-0010](./docs/adr/0010-event-delivery-and-transactional-mail.md)): `SendEmailMessage`
is routed to a Doctrine-backed `async` transport drained by the **`messenger-worker`** Compose
service. Nothing is delivered while that container is down. **`/health/ready` reports it in the body only**
(`jobs.messenger.stale`: oldest due mail > 600 s or unreadable) — the status stays 200, so only an
external keyword monitor on `"messenger":{"stale":true` turns it into an alert (never a bare
`"stale":true` — `challenge_pruning.stale` is true until its cron exists). **Changing `queue_name`,
`table_name` or `redeliver_timeout` in `messenger.yaml` must change `HealthController::
messengerStatus()`'s predicate too** — nothing else fails; `MessengerQueueHealthTest` writes through
the real transports. **Never prune `failed`** — its rows are the undelivered mail. Under
`APP_ENV=test` the same message is routed to `sync` so `MailerAssertionsTrait` works without a
worker.

## Conventions

- **PHP:** constructor property promotion; explicit return types; typed params everywhere; enums with
  TitleCase cases (one deliberate exception: `Currency`'s cases are ISO 4217 codes, `EUR` not `Eur`); curly braces on all control structures; no dead code; no secrets in source.
- **Domain purity:** zero `use Symfony\...` / `use Doctrine\...` in `Domain/`. Doctrine mapping is an
  infrastructure concern. Model the business, not the table.
- **Config:** never read env vars outside `config/` / DI parameters; inject configured values.
- **Validation:** untrusted input is validated at the Infrastructure boundary before reaching the
  Domain. The search-query sanitizer is security-critical.
- **Tests:** Domain gets pure unit tests (no kernel boot); Application/Infrastructure get integration
  tests against a real database (DAMA transactional rollback). Tests run with `APP_ENV=test` against a
  **dedicated test database** (`muzbar_test`) — **never** the dev DB. Descriptive test names. No
  assertions that cannot fail. **Never put work inside `assert()`** — CI's PHP has
  `zend.assertions=-1`, which skips the whole expression, so `\assert(1 === preg_match(…, $m))` never
  fills `$m` there while the dev container (assertions on) stays green. It reached a PR once
  (`SellTest::detailFieldIds()`). Use `if (…) { self::fail(…); }`, which also narrows for PHPStan
  (`assertSame` does not). To reproduce CI locally: `php -d zend.assertions=-1 vendor/bin/phpunit`.
  Build aggregates via a Foundry factory that goes through the aggregate's
  own named constructor (`instantiateWith()`), never around it.
  **DAMA rolls back Postgres, not Redis** — anything cached survives between tests and must be
  cleared in `setUp()` via the `ClearsRateLimiters` trait. The `cache.rate_limiter` pool now backs
  **four** limiters (`login_throttling`, `verification_email_resend`, `password_reset_request` and
  `password_reset_submit`) — plus `launch_signup` on the coming-soon stub — so a test driving `/login`, `/verify-email/resend`, `/forgot-password`
  or either reset route needs it. The cheap proof that you got it right is to **run `make test`
  twice in a row** — a second run that fails is the classic symptom.
  **Redis state is no longer only rate limiters.** `identity-challenge-pruning` added two keys —
  `identity:challenge_pruning:lock` and `identity:challenge_pruning:last_run` — written straight
  through `Predis\ClientInterface` with no pool and no namespace, so `ClearsRateLimiters`'
  `$pool->clear()` **cannot see them**. Use the separate `ClearsPruningState` trait in any test that
  runs the prune command or reads `/health/ready`'s `jobs` section. A leftover heartbeat makes a
  staleness assertion depend on file order; a leftover **lock** is worse, because the command then
  does nothing, logs `skipped: lock_held` and **exits 0** — a test asserting a successful run passes
  against a run that never happened.
  **The session is load-bearing in a functional test now**, because the reset flow stashes its token
  there. Test sessions use `session.storage.factory.mock_file`, which persists across requests within
  **one** `KernelBrowser` — so a test that creates a second client, or reboots the kernel, silently
  loses the flow. Keep a reset scenario inside one client.
  **A repository fetched once in `setUp()` serves entities from Doctrine's identity map**, so a read
  taken after an HTTP-driven mutation can hand back the pre-request object rather than the committed
  row. Fetch a fresh repository from the container immediately before any assertion that must reflect
  a request that just finished.
  **`CategoryTreeLock` under DAMA: the xact advisory lock is held until the *test* ends**, because
  DAMA's outer transaction never commits. Probe it from a second, non-DAMA connection **inside** the
  work closure — a probe after `exclusively()` returns reads "held" even if the adapter took no lock.
  **`NoDdlTest` is ADR-0004's invariant as a test** — it drives every attribute handler and compares
  `public`'s columns and indexes before and after (PostgreSQL DDL is transactional, so a stray
  `ALTER TABLE` is visible inside DAMA). A new schema-writing handler belongs in it.
  **Changing a signed-in user's roles logs them out on their next request** (Symfony compares the
  refreshed user's roles) — grant `ROLE_ADMIN` *before* logging the test client in.
- **Swapping an adapter inside a test needs two things, and each fails silently alone.** Target the
  **concrete class's** service id, never the port alias — Symfony's `ResolveReferencesToAliasesPass`
  rewrites alias references to their target at *compile* time, so a handler's constructor is already
  wired to the adapter's id before the test runs. And call `$client->disableReboot()` first, because
  `KernelBrowser` reboots the kernel before every request and discards container overrides.
- **A test encodes what the code *should* do — never what it was observed doing.** A test written by
  running the code and recording the answer has no source of truth independent of the code, so it can
  never disagree with it. Slice 2 shipped one: it asserted a 404 that directly contradicted an
  approved AC, with a confident message documenting the bug as the design, and stayed green for two
  commits. **When an AC and the implementation disagree, fix one of them on purpose and say which
  won** — do not write the test that ratifies the accident. Where two responses must be
  indistinguishable, assert them against *each other* live, not against two copies of a literal that
  can drift apart while both stay green.
- **A comment or docblock claiming coverage the assertion cannot deliver is the same defect one level
  up.** If a test's docblock names a regression class, verify it actually fails on that regression —
  twice this slice a docblock named a failure mode that was structurally invisible to its assertion.
  The same goes for a commit message or a ticked task: `catalog-schema-inheritance` claimed a
  context-isolation scan that was a 0-byte file. **Deptrac enforces layers, not contexts** —
  cross-context isolation is `CatalogIsolationTest` (copy it for a new context), which also asserts it
  scanned more than zero files so a wrong path cannot pass vacuously.

## Infrastructure footguns (baked-in guards)

These are documented failure modes we design against (see [docs/infrastructure.md](./docs/infrastructure.md)):

- Traefik must be pinned to its network: `--providers.docker.network=traefik`.
- Never expose Redis/Postgres with a public `ports:` mapping — Docker bypasses UFW. Bind admin/data
  ports to `127.0.0.1` only. A pre-commit hook flags violations.
- Use **named** volumes only; anonymous Postgres volumes remember stale passwords.
- Give Redis a password and a stable network alias.
- Health checks probe Postgres + Redis — never `return 'ok'`.
- **`env_file:` outranks the image's `ENV`, so the root `.env` decides `APP_ENV` on a real box** — the
  Dockerfile's `ENV APP_ENV=prod` cannot protect you. `.env.example` therefore defaults to
  `APP_ENV=prod` (the safe value), and `docker-compose.dev.yml` pins `APP_ENV: dev` in `environment:`
  (which outranks `env_file:`) so dev-ness follows the override file you load rather than a value
  someone remembered to change. Verified empirically, not assumed.
  **It already bit:** until 2026-11-13 the box `.env` said `APP_ENV=production`. Symfony treats that
  as an unknown env, so it turned **debug on** (public `x-debug-exception` headers and debug error
  pages) and applied **no `when@prod` block** — no `trusted_proxies`, so rate limiters were one
  global bucket and `isSecure()` was false. Every test, gate and health check stayed green; it
  surfaced only as Sentry tagging events `production`. `deploy.yml`'s smoke check now fails if a
  404 carries `x-debug-exception`. The value is exactly `prod` — never `production`.
- The container writes into the live-mounted `./src` **as root**, so directories it creates (e.g.
  `src/translations/`) become un-manageable by host git and can block a `git pull`. Chown to `1000:1000`
  when it happens; a `user:` mapping in the dev override would fix it at the source.
- **Two dev containers sharing one live-mounted `var/cache/` corrupts it.** `app` and
  `messenger-worker` both bind `./src`, and Symfony warms the cache into a hash-named directory
  before swapping it in — so two processes warming concurrently (which is what happens the first
  time each serves a request after a code change) can leave one holding a container hash whose
  service files the other already replaced. It presents as
  `require(var/cache/dev/ContainerXXXX/getSomeService.php): Failed to open stream` on **every**
  route including the error controller, from an application that is correct and a suite that is
  green. `docker-compose.dev.yml` gives the worker an anonymous volume over `var/cache`. Prod is
  unaffected — no bind mount, so each container already has its own `var/`.
- **PHP scans `conf.d` alphabetically and last-write-wins, so an override file must sort *after* what
  it overrides — and `-` (0x2D) sorts before `.` (0x2E).** `zz-app-dev.ini` therefore loaded *before*
  `zz-app.ini` and every key both files set was silently reverted to the production value. The
  casualty was `opcache.validate_timestamps`: dev ran with it **Off** against a live-mounted `./src`,
  so edited code kept serving the previous version until the container was restarted. **Manual
  verification then exercises code that is not on disk — in both directions**: during slice 3's
  `/verify` it produced one false "the fix isn't working" (the code was already correct) and one
  false pass. `make test` is immune (`opcache.enable_cli = 0`, fresh process per run), which is
  exactly what made it dangerous — the automated gate stayed honest while hand-checks lied. Fixed
  2026-07-30 by installing the dev overrides as `zzz-app-dev.ini`. **When a hand-check contradicts a
  green suite, suspect the runtime before the code.**
- **`DEFAULT_URI` decides every absolute URL built outside an HTTP request** — the Messenger worker
  and every console command. Left at the skeleton's `http://localhost`, every link in every outgoing
  mail points somewhere unreachable, and **no functional test catches it**, because a test runs
  inside a simulated request where the fallback never fires. Set it per environment.
  **It bit on 2026-12-06:** the box `.env` lacked both `DEFAULT_URI` and `MAILER_DSN`, so prod mailed
  `http://localhost:8080` links through `mailpit:1025` from launch until `phase2-gate`. `deploy.yml` now
  fails unless both containers see `DEFAULT_URI=https://muzbar.com`, a non-dev `MAILER_DSN` and a
  `MAILER_FROM` from the box `.env`.
- **`getClientIp()` is the proxy's address until `framework.trusted_proxies` says otherwise** — so a
  rate limiter keyed on it is one global bucket, not one per visitor. Behind Traefik → nginx →
  php-fpm this made both limiters site-wide: five resend POSTs per hour from *anyone* would 429
  *everyone*. No test can catch it — `KernelBrowser` synthesises `REMOTE_ADDR=127.0.0.1`, a value
  that never occurs in production. Configured in `config/packages/framework.yaml`; dev and test
  deliberately disable trust, because dev publishes nginx straight to `127.0.0.1:8080` with no proxy
  in front, and trusting `X-Forwarded-For` there would let anyone reaching that port forge their own
  client IP.
- **Symfony owns client-IP/scheme/host reconstruction — nginx must NOT run `ngx_http_realip_module`.**
  `set_real_ip_from`/`real_ip_header` rewrite `$remote_addr`, which is what `fastcgi_params` passes as
  `REMOTE_ADDR`. Symfony then compares a *public* IP against the private-range trust list,
  `isFromTrustedProxy()` returns false, and `X-Forwarded-Proto`/`-Host` are never read — so
  `getClientIp()` comes out right by accident while `isSecure()` and `getSchemeAndHttpHost()` stay
  wrong, silently un-meeting the precondition `csrf.yaml` depends on. nginx logs the header directly
  (`xff=$http_x_forwarded_for`) instead. Two trust layers that each look right in isolation is the
  trap.
- **`private_ranges` cannot be passed through `%env()%`.** FrameworkBundle special-cases the keyword
  in a `beforeNormalization()` that runs at *compile* time, over the raw value — which is the
  unresolved placeholder. `.env.example` therefore spells the full `IpUtils::PRIVATE_SUBNETS` CIDR
  list out literally. Do not "simplify" it back.
- **A bare `%env(FOO)%` in config makes `FOO` a boot-time dependency of every kernel — including the
  worker, console commands, CI, and `docker build`.** A missing var is `EnvNotFoundException`, not a
  fallback. This took `messenger-worker` down while `make check` stayed green (it only `exec`s into
  `app`) and `/health/ready` stayed 200 (it probes Postgres and Redis, not queue depth). Use
  `%env(default::FOO)%` for optional infrastructure vars — then still set the var everywhere,
  because the fallback converts a loud outage into a silent misconfiguration. **When you add a
  required input to the boot path, enumerate every context that boots, not every context that serves
  traffic.**
- **Redis is now load-bearing for account recovery, not merely for its throttling.** The reset flow
  stashes the plaintext token in the **session** between `GET /reset-password/{token}` and the form
  it redirects to, so that a live account-takeover credential never sits in the URL of a page the
  user types into ([ADR-0011](./docs/adr/0011-password-reset-challenges-modelled-in-the-domain.md)
  decision 8). Sessions are Redis-backed, so **Redis down breaks password reset outright** — the
  route answers with the neutral invalid-link redirect, which is indistinguishable from a bad token,
  so the failure presents to the user as "your link doesn't work" and to the operator as nothing at
  all. Accepted knowingly; recorded here because it is the cost side of that decision and is easy to
  forget when reading only the benefit.
- **A Monolog *channel* decides which logger service writes a record; it decides nothing about
  whether any handler keeps it.** Under `prod` and `test` the top-level handler is `fingers_crossed`
  with `action_level: error`, which buffers everything below ERROR and **throws the buffer away**
  unless an error follows. So a new channel's INFO line — the one thing a healthy background job ever
  emits — is silently discarded in exactly the environment it exists for, while `debug:container`
  cheerfully shows the channel wired up. The prod `console` handler is not a fallback either:
  `ConsoleHandler` emits WARNING and above at normal verbosity, and cron runs at normal verbosity.
  Fixed for `pruning` by giving it a **dedicated handler** *and* excluding it from `main` in both
  environments. **Verified by removing them and re-running**: a green run wrote **zero bytes** to
  stderr and exited 0. When you add a channel for a job whose failure mode is silence, prove a record
  reaches a handler rather than assuming the channel is the work.
- **Never put `SENTRY_RELEASE` in the box `.env`.** `env_file:` outranks the image's `ENV`, so it
  would pin every release to one value and Sentry could not tell a regression from an old bug.
  The release is the git SHA baked in at build; only `SENTRY_DSN` belongs in `.env`.
- **A route requirement's failure mode is a bare 404 that no `catch` can convert.** `{token}` on
  `/reset-password/{token}` is deliberately only `[^/]+`, with the format gate living in the
  `ResetToken` value object, so a mangled token reaches the controller and gets the same neutral
  invalid-link response as an unknown one. A stricter `requirements` regex would dead-end exactly the
  people who need the form (mail clients hard-wrap long lines) and would make the controller's
  `InvalidResetToken` arm dead code. **Nothing will tell you**: every test using a well-formed token
  passes with the strict regex in place.

- **Google's `redirect_uri` is only as right as `trusted_proxies`.** It is built from the request's
  scheme and host, so behind Traefik it is `https://muzbar.com/...` only when trust is configured.
  **Prod trust comes solely from `TRUSTED_PROXIES` in the box `.env`** — there is no `when@prod`
  block, and the image's `src/.env` sets it empty (trust nobody). The box `.env` lacked it until
  2026-11-14, so rate limiters were one global bucket and `isSecure()` false from launch; only the
  first Google deploy's smoke check noticed. `KernelBrowser`
  never goes through a proxy, so **only `deploy.yml`'s smoke check** (`location` of
  `/connect/google` contains the https `redirect_uri`) can catch it. It also fails when
  `GOOGLE_CLIENT_ID` is empty on the box — by design.
- **knpu does no PKCE unless you pick `OAuth2PKCEClient`, and that needs `type: generic`.** The
  default `OAuth2Client` and league's `Google` (`getPkceMethod()` returns null) both silently skip
  it, and the flow still works — so nothing tells you. League also **always adds the `profile`
  scope**; `GoogleProvider` (ours, `final`) removes it. Do not "simplify" back to `type: google`.
- **A passwordless `SecurityUser` has `getPassword() === null`.** Symfony's
  `CheckCredentialsListener` then rejects form login with the same `BadCredentialsException` as a
  wrong password — that is the design (AC-14). Code reading `passwordHash()` must handle `null`.
- **`UserRegistered` now fires for users who are already verified** (Google provisioning). A listener
  on it must not assume "unverified": `IssueVerificationOnUserRegistered` returns early on
  `EmailAlreadyVerified`, or every Google sign-up becomes an `error` → Sentry.
- **The OAuth test seam is the provider's HTTP client, not the provider.** `when@test` in
  `knpu_oauth2_client.yaml` re-declares `knpu.oauth2.provider.google` with
  `FakeGoogleHttpClient` (Guzzle `MockHandler`) as its `httpClient`, so the real scopes, state check,
  PKCE body and error mapping all run. An empty mock queue throws, so no test can reach Google. Take
  the `state` from the start response's `Location`, stay in **one** `KernelBrowser`, and
  `disableReboot()` before scripting it.
- **A failed request in prod flushes the `fingers_crossed` buffer — including framework debug lines.**
  The `request` channel's "Matched route" record carries `request_uri`, so on a Google callback that
  ends in an `error` (provider down, 5xx) the callback's `code` and `state` reach stderr, and
  `doctrine` records carry SQL parameters (emails). Not Sentry — that path is scrubbed — only the
  box's container log. The code is single-use and already spent, so this is accepted for now; it is
  a pre-existing property of every route, surfaced (not introduced) by this slice's log scan.

- **The session target path has exactly one writer and every reader goes through `HttpUtils`.**
  The writer is `SecurityController::login()` on `GET`, behind `IntendedActionPath::fromUntrusted()`.
  A new writer must use that validator; a reader that does `new RedirectResponse($target)` on a
  session value is an open redirect (`GoogleAuthenticator` did, until ADR-0015). "Starts with `/`" is
  not a defence: **browsers strip TAB/CR/LF from URLs and read `\` as `/`**, so `/\t/evil.example`
  *becomes* `//evil.example`, and `%2F`/`%5C`/`%09` do the same after a downstream decode. Symfony's
  own `_target_path` **POST** parameter is a second door we cannot remove; it is safe only because
  `HttpUtils` absolutises and host-checks, and `IntendedActionRedirectTest` proves it.
- **An anonymous `GET` of any protected route overwrites the stashed target** (the firewall entry
  point is a writer too). A test that "probes" `/account` to check it is signed out silently replaces
  the intended action — read `_security_main` from the session instead.
- **The intended action lives only as long as the session: PHP's default 1440 s idle lifetime**
  (`RedisSessionHandler` has no `ttl`, nothing sets `session.gc_maxlifetime`). A registrant who takes
  longer to click the verification link lands on `/account`. Not a bug in the redirect.
- **To make a future action link an overlay trigger** ("Sell Gear"), copy the layout's "Profile"
  link: `<a href="{{ path('app_login', {_target_path: path('app_<action>')}) }}" data-auth-overlay>`.
  Without JS it is an ordinary link; the target is generated from the route, never typed. Protect the
  route itself too, so the entry point covers direct visits — with an **anchored** `access_control`
  regex (`^/profile(/|$)`, not `^/profile`, which would also lock a future public `/profiles/{slug}`). The overlay's background fetch of
  `/login` renders (and so consumes) flash messages on a page whose layout is discarded.

- **A unique violation during `flush()` closes the EntityManager.** The category forms therefore
  re-render from `DbalCategoryOutline` (DBAL), never through the EM — and the attribute admin from
  `DbalAttributeSchema`, with every option action redirecting (303) so the next page gets a fresh EM. For the same reason
  `PostgresCategoryTreeLock` uses DBAL `transactional()` + `EntityManager::clear()` on failure, **not**
  `wrapInTransaction()` — which closes the EM on *any* throwable, so a plain domain refusal (a cycle)
  would leave the request holding a dead EM.
- **Partial-index `where` must be written in PostgreSQL's normalised form** — `(parent_id IS NULL)`,
  parenthesised. Written as `parent_id IS NULL`, every `make migration.make` re-diffs the index as a
  DROP/CREATE. Proved by flipping it.
- **No expression indexes — DBAL re-diffs them forever; store the normalised form instead.**
  `lower(label)` cannot be declared in a mapping, and DBAL's introspection reads an expression column
  (`attnum = 0`) back as a different index, so no spelling fixes it (generated columns and `citext`
  are no better). Case-insensitive uniqueness is a persisted `label_key` = `AttributeLabel::key()`,
  set by the aggregate together with the label, under a plain unique index. `key()` is the one
  definition of "same label" for both the pre-check and the column.
- **`mb_strtolower` can lengthen a string** — full Unicode case mapping turns "İ" (U+0130) into two
  code points, so a 100-char label made a 101+-char key and a SQLSTATE 22001 (uncaught: not a unique
  violation). A stored case-folded key uses `mb_convert_case(…, MB_CASE_LOWER_SIMPLE)` (1:1). Likewise
  a read model's SQL cast must hold the VO's whole range: `NumberRules` bounds are PHP int64, so
  `::bigint`, never `::int`. Both found by `/verify`, not by the suite.
- **Symfony compiles services lazily: a missing adapter fails only when something resolves the
  service.** `cache:warmup` and a green Domain/Application suite prove nothing about the graph — the
  C-13 guard injected a port with no adapter yet, and stayed silent until `CategoryAdminController::
  delete` was hit (26 errors). Land a new port dependency **with** its adapter.
- **A domain exception cannot have a `$code` property** — `\Exception` already declares `protected
  $code` (the int), so a promoted `private readonly AttributeCode $code` is a compile-time fatal (access level and
  type both clash).
  Store it as `$attributeCode` and expose `code(): AttributeCode` (`AttributeCodeAlreadyTaken`).
- **A `readonly class` cannot use a trait whose property is not declared `readonly`** — a fatal
  error at class load, not a lint. `UuidIdShape`'s promoted property says `private readonly` for
  that reason; keep it.
- **phpstan cannot intersect array shapes**, so a read model that adds columns gets its **own**
  `@phpstan-type` rather than widening a shared one: `effectiveFor()` returns `EffectiveRow`, and
  `AttributeRow` stays as `find()` returns it (which has no lineage to report).
- **`make test filter=` breaks on a regex containing `|`** — the Makefile passes `--filter=$(filter)`
  unquoted, so the shell reads the pipe. For an alternation run phpunit directly:
  `docker compose -f docker-compose.yml -f docker-compose.dev.yml exec -T -e APP_ENV=test app php vendor/bin/phpunit --filter='A|B'`.
- **Symfony's default `slugger` maps `&` to `and`** (and follows the request locale), so
  `"Bass & Guitars"` became `bass-and-guitars`. `CategorySlugDeriver` gets its own
  `AsciiSlugger('en', [])` in `services.yaml`; do not "simplify" it to the framework service.

- **A Doctrine mapping block scans its `dir` recursively and reads a subdirectory as a namespace
  segment.** `mapping/embeddable/Price.orm.xml` would map `…\Entity\embeddable\Price`, so the
  `Price` embeddable has its own block (`ListingValueObjects`) over a **sibling** `embeddable/` dir.
- **`@phpstan-import-type` fails `deptrac --fail-on-uncovered`** — Deptrac reads the imported alias as
  a class in the importing namespace. Spell the array shape out instead (`LeafCategoryChoices`).
- **Test-env 404 debug pages embed the test's own call trace**, so a GET and a POST 404 never match
  byte-for-byte. "Indistinguishable" assertions compare like with like, after normalising ids and
  dump ids (`SellTest`).
- **A free-text VO must refuse control characters and invalid UTF-8, not just count length.**
  pdo_pgsql **truncates a string at NUL** (`"Gi\0tar"` is stored as `"Gi"`, under L-3, and the row then
  500s on every hydration), and invalid UTF-8 is SQLSTATE 22021 — an uncaught `DriverException`.
  `CategoryName`'s `/\p{Cc}/u` is the rule; a paragraph field allows `\t\n\r` only. Found by `/verify`.
- **The listing form carries no length constraints.** A Symfony `Length` would answer first, with its
  own wording, and override the failure contract; the value objects are the only bound.
  **Exception: a Details choice/boolean is a `ChoiceType`**, which rejects a tampered option itself
  (its `invalid_message` is the contract's wording) before the Domain sees it — so no HTTP test can
  catch a Domain that accepts any UUID; `AttributeRuleTest`/`ListingTest` do.
- **The repository is the only writer of attribute values.** `listing_attribute_value` is unmapped:
  an EntityManager flush, a Foundry `create()` or any other save that skips
  `DoctrineListingRepository::save()` persists **none**, silently. `ListingFactory::withValues()`
  revises through the aggregate and saves through the repository; do likewise. Reads come from the
  `postLoad` listener (`ListingAttributeValuesLoader`) — skip it and the property is uninitialised
  (loud). That is **one SELECT per hydrated `Listing`**: list pages read through DBAL, never by
  hydrating aggregates in bulk (N+1).
- **Two saves of one listing share the tree lock, so `writeValues()` locks the listing row
  (`FOR UPDATE`) before its delete-and-reinsert** — without it the second INSERT dies on 23505. Do
  not drop it because the flush's `UPDATE` "already locks the row": that only happens because
  `revise()` swaps VO instances, which Doctrine compares by identity.
- **`ReviseListing::$attributes` has no default on purpose** — a revise replaces the whole set, so
  `[]` clears every value; a caller must say so.
- **`listing_attribute_value` is invisible to every Doctrine safety net** — unmapped *and* excluded by
  `doctrine.dbal.schema_filter`, so `make migration.make` and `schema:validate` see nothing. AC-6's
  `information_schema`/`pg_constraint` test is its **only** shape guard: any column change is a
  hand-written migration **plus** an AC-6 update.
- **PDO hands a PostgreSQL array back as a `{…}` string.** `schemaOf()` aggregates option ids with
  `array_to_json(array_agg(…))` and decodes JSON; do the same for any new array column in a read.
- **Blank Details fields are omitted from `ReviseListing`, and revise replaces the whole value set —
  so blank = clear.** The edit page also drops stored values whose attribute is no longer on the form,
  or the next save would be refused for an attribute the seller cannot see — the dormant ones survive
  anyway, because `revise()` carries them over itself (L-17).
- **The isolation scans strip PHP comments first** — a Domain docblock names `listing_attribute_value`.
  A new scan that greps raw source flags documentation as a dependency.

- **Dispatch after `holdSteady()` returns, never inside it.** Inside the closure the save is flushed
  but **not committed** — a listener would act on a publish a later rollback undoes (and a mail
  already sent cannot be rolled back). The handler `return`s `$listing->releaseEvents()` from the closure and
  dispatches outside (ADR-0021 d.5, ADR-0008 amendment: *"after save" means after the transaction
  that holds it commits*). A crash between commit and dispatch loses the event — accepted, no
  listener yet. `CategoryTreeLockTest` records whether the lock was held at dispatch (mutation (i) —
  **its only catcher**).
- **`required` is never retroactive — do not add a sweep.** L-13 is checked only on writes that are
  or make a listing public, so an admin marking an attribute required (or narrowing bounds) leaves
  every published listing untouched until its seller's next save. That is the owner's decision
  (D11.2), not a gap: a job that re-checks, unpublishes or flags published listings is a new
  decision, not a fix. Drafts and withdrawn listings never check it (L-11).
- **The public read never selects `seller_id`** — `DbalSellerDrafts::findPublished()` names its
  columns, and `PublicListingTest` asserts the *SQL* (via `QueryRecordingStatement`), not just the
  HTML (mutation (l) — **its only catcher**). Not "selected and not rendered": a column the page
  never read is one no template change can leak. Contact channels are their own slice.
- **`/listings/{id}` has one 404** for draft, withdrawn, unknown and malformed ids, for everyone
  including the seller (no preview), and **no route `requirements`** (a route-level 404 differs).
  The status filter is in SQL, never PHP (mutation (k)). A malformed id issues no query.
- **POST 404 parity must normalise CSRF tokens too** — the test-env debug 404 embeds the request's
  `_token`, so `ReadsListingPages::normalised()` strips tokens, ids and dump ids. Bob's *valid* token
  for Ann's listing is minted through the real CSRF token manager (`mintToken()`), or the test
  proves the 403, not the 404. "Identical body" signed-in vs anonymous compares `article.listing`
  (the layout nav differs).
- **A template must not reference a route that does not exist yet** — `path()` throws at render, so
  the withdraw form landed with the withdraw route, not with the edit page that shows it.
- **`published_at`'s introspected default is `NULL::timestamp with time zone`**, not a literal
  `NULL`; a shape test accepts both.

- **Dormant values are kept by revise and dropped by re-file — never "clean them up"** (L-17,
  ADR-0022). A value whose attribute is archived or left the lineage is what makes restore and an
  undone move lossless. A sweep, a "drop on save" or a `dormant` flag column is a new owner decision
  (retroactive, C-22), not a tidy-up. They block hard delete of their attribute (C-25 counts them).
- **Archived names stay reserved, so restore takes no facts.** `codesDefinedOn()`, `isLabelTaken()`,
  `existsForCategory()` and both unique indexes read archived rows **on purpose** (C-29). Freeing a
  name (a filter there, a partial index) turns restore into a fourth door to C-21 and C-17: it must
  then read the branch under the lock and get a `CategoryTreeLockTest` case.
- **Active-only is the default read; `optionLabels()` deliberately is not.** `schemaOf()` and
  `effectiveFor()` drop archived attributes and options — `schemaOf()` in its **JOIN** conditions, so
  a choice whose options are all archived is an empty rule, not a vanished one. `optionLabels()`
  labels any stored id, so a **stale** "Brand: Fender" stays on the public page. Archived rows are
  read only by name: `archivedDefinedOn()`, `find()`/`optionsOf()`' `archivedAt`, `optionsFor(…, keep)`.
- **C-18 counts active options: `countActiveForAttribute()`** (renamed from `countForAttribute()` —
  a port method whose meaning narrows changes its name). Asked whenever an *active* option leaves the
  active set, by archive or delete; deleting an archived option never meets it.
- **`keep` takes the *choice* attributes' stored values only.** The seller edit page passes them to
  `optionsFor(…, keep)` so a stale option renders selected. Any other value is wrong there twice: a
  non-uuid text in `id IN (…)` is a uuid cast error → 500, and a uuid-shaped one (an archived
  option's id typed into a text field) would put that option onto the choice select.
  `SellController::detailsSchema()` builds `keep` from the choice rows — do not widen it.
- **Every facet/search query must filter archived rows** (plan Risk 3). A naive `GROUP BY option_id`
  over `listing_attribute_value` counts dormant and stale values and archived attributes. Scope to the
  subtree + `status = 'published'`, active-schema attributes only, join options
  `AND archived_at IS NULL` — and take the `EXPLAIN` on **that** query.

- **Every public page renders through sass-bundle, so no `var/sass/` = a 500 on every page** (dev and
  test: "run sass:build"). `make test` and CI build it first; a fresh dev checkout needs `make sass`.
- **`public/index.php` `chdir()`s to the project root** — sass-bundle 0.10.0 names its output after a
  cwd-relative `realpath()`, so FPM (cwd `public/`) and the CLI disagreed and dev 500'd. Run
  `sass:build` from the project root too. Remove the `chdir` when the bundle fixes it.
- **Never `asset-map:compile` in the dev checkout** — `public/assets/` then shadows the dev asset
  server and dev serves stale CSS. Only the image build compiles. **An in-process test cannot see a
  missing asset** (it renders the `<link>`, nobody fetches it): prod 404'd every asset for months
  while green. The Dockerfile `ls` and `deploy.yml`'s stylesheet fetch are the guards.
- **`url()` in a Sass partial resolves relative to the entry file** (`public.scss`), not the partial.
- **No `var/tailwind/` = a 500 on every admin page, in every env including `test`** (AssetMapper
  cannot resolve `@import "tailwindcss"` in the source). CI and `make test` build it; a local green run
  proves nothing if `var/tailwind/` is left over — delete it to reproduce CI.
- **Admin styling is Tailwind, public is SCSS — never cross them.** `admin.css` scans only the admin
  template dirs (a new one adds an `@source` line) and only `admin/layout.html.twig` links it. A new
  admin section adds its link to that layout's menu. Read `kind` (or any query value) there with
  `query.all()`, never `query.get()` — `?kind[]=x` 500'd every admin page until a test caught it.
- **A page under `base.html.twig` gets Umami.** A page with a token in its URL, or a custom error page,
  must empty `{% block analytics %}`. A new admin template must extend `admin/layout.html.twig`.

**The listing wizard** ([ADR-0027](./docs/adr/0027-symfony-ux-under-assetmapper-live-component-renders-controller-writes.md)):

- **The live endpoint writes nothing.** `ListingForm` has no `#[LiveAction]` and injects no handler,
  repository or `Categories` port; `ListingFormIsolationTest` scans for all three (mutation (a)). A
  Live Component that needs to write must justify, **in its own ADR**, why the page's POST cannot.
- **`details_for` is read from the raw body once and validated before anything trusts it.**
  `SellController` reads `$request->request->all()` (never `InputBag::all('listing_form')` — the
  string-vs-array footgun), checks it against the **offered** category choices — invalid is **empty**
  on `/sell` and the **stored category** on edit — and builds the form for it. Details are forwarded
  and "Save and publish" honoured **only when `details_for` = the submitted category**; otherwise
  `/sell` drafts without details (mutations (b), (c), (n), (o)). On **edit**, `details_for` = the
  **stored** category is the JS-free path (forward, L-10 drops on a re-file, no publish); **any other**
  valid value (a failed or in-flight morph) is a 422 root error "The details shown are for another
  category. Reload the page." with nothing written — revise replaces the whole set and blank = clear,
  so forwarding another category's Details silently deleted values (found by `/verify`). The 422
  re-renders the **validated** `details_for` (`SellController::view()`), never the submitted one.
- **`ListingPublished` now also comes from create** (`/sell` "Save and publish", via
  `DraftListingHandler`), dispatched after `holdSteady()` returns. `search-alert-match` (14) and any
  other listener must not assume a publish follows a revise.
- **Stimulus and the live controller exist in prod only because the image builds them** —
  `composer install`'s `importmap:install` auto-script (`assets/vendor/` is gitignored) and then
  `asset-map:compile`. The Dockerfile `ls`-asserts `stimulus.index-*.js` and `live_controller-*.js`,
  and `deploy.yml` fetches the live controller's URL from `/login`'s importmap (it is `fetch: lazy`,
  so never modulepreloaded). **A new Stimulus controller or importmap package adds its own `ls` line**
  — no in-process test fetches what it renders (the public-styles lesson again).
- **`importmap:require` rewrites `importmap.php` and strips `declare(strict_types=1)`.** Put it back
  after every `importmap:require`/`remove`, or php-cs-fixer fails the build.
- **Invalid UTF-8 in `formValues` 500s the component.** A refused POST (`"ab\xC3"` in the
  description, a 422) re-renders it, and its state is JSON in `data-live-props-value` —
  `json_encode` fails. `#[PostMount(priority: -10)] scrubFormValues()` `mb_scrub`s every string
  after the trait extracts them. The page itself renders the bytes fine (Twig substitutes).
- **`data-loading="addAttribute(aria-busy)"` sets `aria-busy=""`, which ARIA reads as false** — so
  the listing form uses no directive: Live's loading plugin itself sets `aria-busy="true"` on the
  component root during a request, and `_forms.scss` dims `[aria-busy="true"] .listing-form-details`.
- **A network-level morph failure wedges the component until a reload** (ux-live-component 3.8.1,
  hand-check 3a): the root keeps `aria-busy="true"`, the Details stay dimmed, and later category
  changes send no request. Nothing is lost — the page can still be submitted, and **AC-16b's guard
  (`details_for` neither submitted nor stored → 422) is the only thing that stops a wedged page from
  saving the wrong Details** (blank = clear). Never "simplify" that guard away. Recovery handling
  is a known ceiling; re-check after any ux-live-component upgrade.
- **The morph's statement budget (AC-8: `/sell` ≤ 3, edit ≤ 5; one more with a
  Brand chosen beside a Model field, ADR-0045) excludes the one `identity_user`
  SELECT** — Symfony refreshing the signed-in user on every authenticated request, not the
  component. Count it and every budget is off by one; filter it by name, nothing else.
- **No user or someone else's listing on a live request is a 404 — never `AccessDenied`.** The
  firewall's entry point would run and overwrite the stashed target path (the overlay's intended
  action, ADR-0015; mutation (q)). No `access_control` rule for `/_components` either: the
  component's per-render `DbalSellerDrafts::find()` is the guard (mutation (e)).
- **`ListingForm` must be mounted with the controller's form** (`<twig:ListingForm :form="form" …>`):
  the first render is the controller's form, errors and all; only **re**-renders build it in
  `morph()`/`instantiateForm()`, which throws without one.
- **The test-env debug 404 echoes the posted live props** (the request is in the trace), so "no
  listing data in the response" cannot be asserted on the raw body — `ListingFormComponentTest`
  compares the exception `<h1>` of the two 404s and asserts no `data-live-props-value`.

**The search page's enhancement** ([ADR-0028](./docs/adr/0028-search-page-enhanced-by-re-requesting-itself-the-url-is-the-state.md)):

- **The page is the component.** Never a fragment endpoint, a `Sec-Fetch-*`/`X-Requested-With`
  branch, or a Live Component for `/browse` without its own ADR — each is a second rendering path
  and, here, a second place to keep the `browse` limiter. `BrowseUiTest` (AC-1) and the scans
  (AC-2) bite.
- **The status line lives outside `<main>`** (inside the `data-controller="search"` wrapper). Inside,
  it is replaced on every swap and screen readers stop announcing — nothing else notices.
- **Control ids are built from meaning** (`search-q`, `search-f-<attr>-<value>`,
  `search-r-<attr>-min|max`, `search-price-*`). Focus restoration depends on them; a `loop.index`
  id silently moves focus to the wrong checkbox (mutation (e)).
- **No `input` listener on `/browse`, ever** — no search as you type (the box is CPU-bound,
  ADR-0026). The text box searches on submit only; the scan fails on `input->` or `'input'`.
- **`data-search-url` is built from the surviving query** (`searchParams` in Twig), never the raw
  query string — the controller pushes it.
- **The compiled `controllers/search_controller-*.js` has its own Dockerfile `ls` and `deploy.yml`
  fetch** — app controllers follow ADR-0027's rule too. A new controller adds both.

**Seller contact handles** ([ADR-0029](./docs/adr/0029-seller-contact-handles-a-seller-profile-in-listing-derived-on-the-public-read.md)):

- **The public read names `seller_id` exactly once — in `p.seller_id = l.seller_id`.** Never in a
  select list, a `WHERE`, or PHP. `PublicListingTest` strips that one string and asserts nothing
  else names it. The opt-in is decided **in SQL** (`CASE WHEN p.phone_shown THEN p.phone END`),
  never by a PHP `if` on a raw handle. `LEFT JOIN`: a seller with no row still has a page.
- **Handles are derived, never copied** onto `listing_listing`. A sync job or a denormalised column
  would make consent withdrawal late. Every public listing page now joins the table — migrate before
  or with the code.
- **`trim($raw, ' ')`, never `trim()`** — the default list eats `\0`, laundering `"bassmax\0"` into a
  valid handle. Same reason the profile form has **`trim: false`** (Symfony's form trim strips
  control characters). Regexes carry **`/D`** (else `$` matches before a trailing `\n`) and **no
  `/u`** (ASCII whitelist refuses non-ASCII digits by construction).
- **The profile form has `allow_extra_fields: true`** so a posted `seller_id` is ignored rather than
  422-ing the save; the seller id comes **only** from the session (L-20).
- **A new channel = a VO + a column pair + one `CASE`** in `findPublished()` + `contactsOf()`. Never a
  domain event carrying a handle (PII in every listener and queue row).
- **`listing_seller_profile` is on the erasure list** (ADR-0009 amendment); no FK, orphans possible.
- **A later profile save is one full-row `UPDATE` of all four columns, never a flush.** A flush names
  only the changed columns and `find()` → `save()` holds no lock, so two tabs merged into
  `phone_shown = true, phone = NULL` (L-18 broken in the row). Found by `/verify`; the adapter
  detaches after the write. The first save still INSERTs through the EM (the 409 race needs it).

**The seller-contact relay** ([ADR-0030](./docs/adr/0030-seller-contact-relay-an-enquiry-in-listing-relayed-through-a-port-that-delivers.md)):

- **The message text is never stored, logged, or put in an event** — command → `Relay` → mail body.
  `listing_enquiry` has no text column (`RelayPrivacyTest` checks `information_schema`). Its only
  residual is the queue: `messenger_messages` until delivered, `failed` forever (ADR-0010 amendment).
- **Addresses exist only inside `RelayForListing`.** Never add a port that *returns* an address;
  nothing under `Domain/Listing`, `Application/Listing` or `Infrastructure/Listing` reads
  `identity_user`. `spam-reports` prints ids only.
- **The enquiry mail has no `Reply-To`; the answer mail's `Reply-To` is the seller.** Swapping or
  "adding the obvious Reply-To" leaks the buyer — mutations (f)/(h).
- **Send saves then relays; answer relays then saves.** Each call site names the other. Never
  "align" them: a saved `answered_at` with no mail would make L-24 refuse every retry.
- **`firstMessage()` vs `fromString()` — never align them.** The enquiry's door refuses links; the
  answer is exempt on purpose (spam flows buyer → seller). The controller pre-parses with
  `firstMessage()` so a refused text costs no limiter token, which hides the handler's own choice
  from HTTP tests — `EnquiryHandlersTest` is what catches it (mutation (y)).
- **`LINK_TLDS` leaves English-word TLDs out on purpose** (`to no it us by so at is`); growing it is
  one line, any-letters is a rejected alternative (`great.Thanks`).
- **Three limiters, keyed by user/listing id, never IP, in the order hourly → daily → listing, after
  the published check, a valid form and the L-22 pre-check.** Not raised in the test env — tests exhaust them.
  **Every refusal beside a limiter asserts "costs no token"** — AC-9 lacked it, so an own-listing
  retry drained the listing bucket and 429'd every buyer (found by `/verify`).
- **A report triggers nothing** — no mail, no event, no threshold. Suspension is a future Identity
  slice that may read the facts.
- **The "Message the seller" link lives outside `article.listing`** (`aside.listing-relay`), so the
  article stays byte-identical for every viewer (`PublicListingTest`, mutation (u)).
- **The enquiry page empties `{% block analytics %}`** (its URL names a private conversation); the
  contact page keeps it (public listing id only).
- **`/enquiries/{id}` 404s for everyone but the seller, by SQL** (`enquiryFor()` filters
  `seller_id`) — so dropping L-23 in the aggregate is visible only to `EnquiryTest` (mutation (d)).
- **The framework's `security` channel logs the signed-in user's email at debug on every request.**
  A "no address in any log" test scans what can leave the box (the `app` channel, warning+), as
  `GoogleSignInPrivacyTest` does; the message text is scanned everywhere.

**Listing expiry** ([ADR-0031](./docs/adr/0031-listing-expiry-a-predicate-on-a-stored-instant-renew-rechecks-like-publish.md)):

- **Expired is a predicate, never a status or a job.** No `ListingStatus::Expired`, no sweep, no
  flag column. A late job would leave gear public; a comparison cannot be late.
- **`:now` comes from `Clock`, bound as a parameter — never `now()`/`CURRENT_TIMESTAMP`** in any read
  (the AC-16 scans; the migration's backfill is the one exception). Read it **once** per request.
- **Live at the expiry second:** `expires_at >= :now`, `isLiveAt()` is `$now <= $expiresAt`. Test both
  sides of every boundary.
- **Every new public reader adds the predicate** (a sitemap, a feed, Phase 3's API, item 14's
  matching) — there are four copies today (the renewal selection is the fourth) and nothing else
  will notice a fifth missing one.
- **An "expired" flag is `(expires_at >= :now) IS NOT TRUE`, never `expires_at < :now`** — the
  latter is NULL for a NULL expiry, so it disagrees with the live predicate (found by `/verify`).
- **Two test runs at once share one Redis** — each `setUp()` clears the limiter pool, so a parallel
  run (a reviewer agent's, say) turns 429s into 303s. Never run suites concurrently; rerun alone.
- **Never move `published_at` on renew** — that turns renew into a free bump (a paid feature later).
- **Fixtures are relative to the real now** (`ListingFactory::defaultPublishedAt()`, `yesterdayAt()`);
  a fixed calendar date in a published fixture goes dark 30 days later with no code change. A raw
  `INSERT` of a published row must set `expires_at`.
- **Catalog's guards stay blind to expiry** (C-23…C-26) — an expired listing can be renewed.
- **`MovableClock::install()` before anything resolves `SystemClock`** (right after `disableReboot()`
  / `bootKernel()`), or the swap is silently ignored.
- **The commit-msg hook rejects subjects over 72 characters** — it fails after the pre-commit stage
  passed, so check `git log` that the commit landed.

**Renewal reminders** ([ADR-0032](./docs/adr/0032-renewal-reminders-on-scheduler-a-claim-then-mail-in-one-transaction.md);
runbook docs/infrastructure.md §*Listing: renewal reminders*):

- **A system write of a `Listing` is a claim, never `save()`.** `saveRenewalReminder()` is the only
  writer of `renewal_reminded_for`: `UPDATE … WHERE status = 'published' AND expires_at = :for AND
  renewal_reminded_for IS DISTINCT FROM :for`, `rowCount() === 1`, then detach. The job loads a
  listing without excluding its seller, so a `save()` would revert their concurrent edit (mutation
  (h)). A future job that writes a listing follows the same shape (ADR-0019 amendment).
- **Claim, then mail, both inside `holdSteady()`.** Atomic only because `async` is
  `doctrine://default` — the enqueue is an `INSERT` in the claim's transaction. **If `async` ever
  leaves PostgreSQL, re-read the call site**: the order then keeps the leftover benign (one duplicate
  mail), not absent. Never mail first (a raced renew gets a wrong mail) and never outside the closure.
- **The recurring message needs its `from` anchor.** The worker restarts hourly (`--time-limit=3600`)
  and an unanchored `every('1 hour')` counts from each start, so it would never fire. Not stateful, no
  `processOnlyLastMissedRun`: the selection is "due and not reminded", so the next tick catches up.
- **Delete the Flex recipe's `src/Schedule.php` after any `symfony/scheduler` recipe update** — it is
  namespace `App`, outside the layers (Deptrac `--fail-on-uncovered` fails), and a second schedule
  named `default`.
- **`DefaultScheduleTest` is the schedule's only guard** (one message, that command, :23 UTC, worker
  consumes `scheduler_default` before `async`). identity-challenge-pruning's AC-35 ("Scheduler is not
  installed") was retired in T9 with ADR-0012 d.5's amendment. Its compose check **skips inside the
  dev container** (`docker-compose.yml` is outside `src/`); CI reads it.
- **A fourth Redis key DAMA does not roll back:** `listing:renewal_reminders:last_run` (no TTL, no
  lock). Tests that run the command or read `jobs.renewal_reminders` use `ClearsRenewalReminderState`
  in `setUp()` and `tearDown()`.
- **The `renewal_reminders` Monolog channel rides the `pruning` handler** and is excluded from `main`
  in test and prod — the same silent-INFO trap. A new job channel needs both edits.
- **The selection is the fourth copy of "live"**, bound `:now`/`:due_by` from one `Clock` read per run
  (`ListingIsolationTest`'s clock scan now covers `DoctrineListingRepository.php`). Selection and the
  health count share one SQL fragment, `DUE_FOR_REMINDER` — never fork it.
- **Stopping `messenger-worker` stops reminders as well as mail.** No index on the selection
  (`ponytail:` names the partial index); one poison row aborts the run until fixed (`ponytail:`).

**Search alerts** ([ADR-0033](./docs/adr/0033-search-alerts-a-notification-context-criteria-as-surviving-browse-parameters-dormant-not-pruned.md)):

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

**Search-alert matching** ([ADR-0034](./docs/adr/0034-search-alert-matching-enqueue-only-listener-one-fragment-one-notice-derived-unsubscribe.md);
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

**Directory** ([ADR-0036](./docs/adr/0036-directory-context-service-provider-copied-lifecycle-geopoint-two-doubles-tick-guarded-by-version.md)):

- **Directory imports nothing from another context** — no port, no foreign VO; the owner id comes
  from the session. `DirectoryIsolationTest` proves it. `PhoneNumber`/`TelegramHandle` and the
  consent tick are **copies** of Listing's (each docblock names its twin); never "deduplicate" them
  into a shared type or trait — two owners, free to diverge. Same for the lifecycle: no base class
  with `Listing` (its publish has a gate, this one has none on purpose).
- **The `version` column is the D-8 guard — never remove it to "simplify"**, and never switch the
  save to a full-row `UPDATE`: the row also holds `status`, so a stale revise would republish a
  withdrawn place. `OptimisticLockException` closes the EM: the 409 re-renders from the submitted data.
  **`version` makes every flush of the aggregate refusable, so every write path catches it** — edit is
  a 409, withdraw a 303 + flash. A new write path (an admin action, a publish button) needs its own
  answer, or a double-click is a 500 (found by `/verify`). It catches overlapping saves only, not a
  tab left stale for minutes (no version in the form, by design).
- **`GeoPoint` is decimal-only** (`is_numeric()` accepts `1e1`, `0x1A`), rounded to 6 dp, `+ 0.0`
  against `-0`, and **never nullable** (a null embeddable hydrates as an object of nulls → `TypeError`).
  Coordinates are `TextType`, not `NumberType` — the VO is the only parser.
- **Owner routes live under `/my-places`; someone else's place is 404, never 403** (the entry point
  would overwrite the stashed target). The edit POST calls `DbalPlaces::findOwned()` **before** the
  handler, or Bob's invalid input on Ann's place is a 422 that leaks existence. Withdraw: CSRF (403) first.
- **The public read names its columns, filters `status = 'published'` in SQL, never selects
  `owner_id`, and reaches a handle only through `CASE WHEN <ch>_shown`.** One statement.
- **`QueryRecordingStatement` sees prepared statements only** — a parameterless `executeStatement()`
  goes through `PDO::exec` and is invisible to "GETs write nothing" scans (found by mutation (r)).
- **A bad-CSRF 403 is logged at `request.ERROR`** (Symfony's `ErrorListener`, app-wide); Sentry drops
  it as a 4xx. A "refusals are silent" test must exclude it.
- **`directory_service_provider` is on the erasure list**; no FK, orphans possible.
- **Rooms are replaced, never mutated** — every room write assigns a new `list<Room>`, which is the
  only way Doctrine's `===` change detection (and so the `version`) sees it. A `Rooms` collection with
  a mutable inner array, or rooms moved to a table written beside the flush, makes two tabs silently
  overwrite each other's rooms (ADR-0037 D4; AC-14, mutation (i)). A no-op remove assigns nothing.
- **`RoomListType` is the one encoder and decoder of `rooms`; its JSON keys are frozen** (renaming one
  strands every stored row). Hydration goes through the VOs and **fails loudly** — removing a currency
  from Directory's `Currency` or tightening a room rule is a data question first (row check in
  docs/infrastructure.md §*Directory: rooms*).
- **Three `Currency` enums, two mirrored.** Listing ↔ Search are pinned by `CurrencyMirrorTest`;
  Directory's copy is deliberately not (nothing reads its rate). Directory's `Price` keeps Listing's
  default `trim()` so the two accept the same inputs (AC-4).
- **The edit POST checks the room in the `findOwned()` row before the handler** (an unknown room is a
  404 even with invalid input); a removed-by-another-tab room is the handler's `RoomNotFound`, the same
  404. Remove: CSRF (403) first; an unknown well-formed room id is a no-op success.

**The directory map** ([ADR-0038](./docs/adr/0038-directory-map-osm-raster-tiles-through-an-nginx-cache-places-is-the-component.md);
runbook docs/infrastructure.md §*Directory: map tiles*):

- **`/places` is one route, one statement, one limiter token.** Never a fragment/JSON endpoint, a
  header branch (`isXmlHttpRequest()`) or a second statement for the total or for "more pins" —
  `PlacesIndexTest` counts statements. More than 20 in view is a `ponytail:` (zoom in or page).
- **Drop, never refuse.** `kind`, `bbox`, `page` are read once from `$request->query->all()`; a bad
  one renders the page without it (200). Never `InputBag`'s typed getters (a 400 on `kind[]=x`).
- **`BoundingBox` clamps; `GeoPoint` refuses — never "align" them.** Clamp **before** D-20's
  `west ≤ east`; no antimeridian crossing (a crossing box is dropped). No `contains()` in PHP — the
  SQL `BETWEEN` is D-21's one definition (edges inclusive; mutation (c)).
- **The map container and status line live outside `<main>`** — inside, every swap destroys Leaflet.
- **Programmatic map moves never fetch** (the `quiet` flag): a `panTo` from a card swipe that
  re-requested would change the list under the visitor's thumb. Only a user `moveend` fetches.
- **Pins are `L.divIcon`, never `L.Icon.Default`** — its image URLs resolve against the CSS's
  location and 404 under AssetMapper. `PlacesMapScanTest` scans for it.
- **No `tile.openstreetmap.org` in JS or Twig** — the browser talks only to muzbar.com; tiles come
  from `/tiles/{z}/{x}/{y}.png`.
- **The tile proxy forwards no client header** (`proxy_pass_request_headers off`). nginx's default
  forwards every request header, so OSM would get the **session cookie** and Traefik's
  `X-Forwarded-For` (every visitor's IP). Only `Host`, `User-Agent` and `Referer` are set.
  `TileCacheConfigTest` reads both confs (skipped inside the dev container; CI reads them — to run
  it locally, mount `docker/` at `/var/www/docker` in a `run --rm` of `app`).
- **The tile cache key is `"tiles/$1/$2/$3"`, never the default** — the default includes the query
  string, so `/tiles/0/0/0.png?r=<random>` is a MISS that reaches OSM every time and the cache stops
  protecting the box's IP. OSM answers x/y beyond 2^z with a **400**, cached 1 h with 404s. The
  location is `limit_except GET` (a POST would be forwarded with its body) and verifies the upstream
  certificate (`proxy_ssl_verify on`, the image's CA bundle). `TileCacheConfigTest` pins all three.
- **The map reads the bbox from `main[data-places-url]`, never the address bar** — the server may
  have dropped or clamped it, and a programmatic move never refetches to correct the mismatch. It
  sends bounds with `toFixed(6)`, never `toBBoxString()`: JS prints `|x| < 1e-6` as `5e-7`, which
  `BoundingBox` refuses, silently unfiltering the list.
- **The nginx confs are envsubst templates now** (mounted at `/etc/nginx/templates/default.conf.template`):
  `${TILE_PROXY_CONTACT}` is filled at container start, from the box `.env` (deploy refuses it empty).
  A new `${VAR}` in the conf must be in nginx's `environment:` in **every** compose file (prod, dev,
  bench), or nginx serves the literal. The tile regex is **double-quoted** — `{1,6}` unquoted opens a
  block and nginx fails to start. After editing a bind-mounted conf, `up -d --force-recreate nginx`.
- **OSMF can block the box's IP**, and then every map goes grey at once; stale cache keeps serving,
  the list still works, PMTiles is the exit (ADR-0038). `/tiles` has no per-visitor rate limit
  (`ponytail:` — Traefik `rateLimit` on `/tiles`). The cache lives in the container: lost on recreate.
- **The `places` limiter shares the `cache.rate_limiter` pool** (`ClearsRateLimiters`); 1 000 000 in
  the test env. A test wanting the 429 exhausts `limiter.places`.
- **Leaflet's JS, CSS and `places_map_controller` each have a Dockerfile `ls` and a `deploy.yml`
  fetch** (from `/places`' importmap — the CSS is a `data:` shim there, not a `<link>`; `/login`'s
  importmap lacks them), plus `/tiles/0/0/0.png`. Re-add `declare(strict_types=1)` after
  `importmap:require`.
- **A 429 (like a bad-CSRF 403) still writes Symfony's own `request.ERROR` line** — Sentry drops it as
  a 4xx. A "refusals are silent" test allows exactly that one framework record (`PlacesIndexTest`).

**The pin picker** (directory-pin-picker; ADR-0038 amendment):

- **The map writes into the form, never past it.** No `fetch`, `submit()`/`requestSubmit()`,
  geolocation or storage in `pin_picker_controller.js` (`PinPickerScanTest`). A picker that saves on
  its own is a second write path and a second parser.
- **Every input write is `toFixed(6)` of `latlng.wrap()`** — `String(0.0000005)` is `5e-7`, which
  `GeoPoint` refuses, so an owner near the equator would get a refusal for a number they never typed.
  `valueAsNumber` and `setAttribute('value', …)` print with the same JS rule, so the scan refuses
  them too — "every `.value =`" is not "every write" (found by `/verify`).
- **The map has `keyboard: false`** (like the pin): Leaflet's keys only pan and none places a pin, so
  a focusable map is a dead tab stop. The two inputs, before it in the DOM, are the keyboard path.
- **The JS "valid pair" is `GeoPoint::parse()`'s grammar verbatim — change both in one PR.** The scan
  extracts the pattern and `MAX_INPUT_LENGTH` from `GeoPoint.php`. Never `Number.isFinite(Number(v))`
  (accepts `1e1`/`0x1A`, so the pin would show a point Save refuses). It only decides whether a pin is
  drawn.
- **Targets go in the form type's `attr`**, so they travel with the field. The plan's reason —
  "a `form_row(…, {attr: …})` override replaces `step`/`min`/`max`" — was **wrong**: `FormRenderer`
  merges `attr` with `array_replace` (mutation (m) was equivalent). Verify a framework claim before
  building a guard on it.
- **`sync` is on `change` only** — no `input`/key listener (a pin jumping per keystroke).
- **Its compiled file has its own Dockerfile `ls` and a `deploy.yml` fetch from `/places`' importmap**
  (the form is behind login; every app controller is in every page's importmap).
- **Resolved by `listing-location`:** inside a Live Component a value written without an event is
  reverted by the next morph, so `setPin` now dispatches a bubbling `change` on both inputs (under a
  `writing` flag `sync` returns on) and the listing form's map wrapper is `data-live-ignore`
  (ADR-0039 D8). The place form behaves as before.

**Listing location** ([ADR-0039](./docs/adr/0039-listing-location-a-grid-area-snapped-in-the-domain-optional-two-nullable-doubles.md)):

- **Blank = clear covers the location.** Revise replaces it, so the edit page pre-fills the stored
  area; a new writer (the API, an import) sends it back or clears it on purpose (AC-13, mutation (l)).
- **Never store, log or echo the exact pin.** Only `Location::fromInput()` sees it; `InvalidLocation`
  messages are fixed. Readers show the stored columns as they are — never re-snap or compute in PHP.
- **Snap with `round()`, never `floor()`** — `59.35 / 0.05` is `1186.9999…`, so `floor` moves the
  area a cell south on every save. Keep the outer `round(…, 2)` (float noise) and `+ 0.0` (`-0`).
- **A Stimulus writer inside a Live Component dispatches `change`** after writing (`.value =` fires
  nothing; the next morph reverts it), ignores its own event (the `writing` flag), and marks the DOM
  it owns `data-live-ignore`. `PinPickerScanTest` and `ListingFormLocationScanTest` pin both.
- **The `Location`/`GeoPoint` grammar is pinned byte-for-byte by `PinPickerScanTest`** — change both
  (and the picker) in one PR.
- **The CHECK `chk_listing_listing_location_pair` reaches PHP as a generic `DriverException`**
  (SQLSTATE 23514 — DBAL has no subclass for it); assert `getSQLState()`. It is invisible to
  `schema:validate`; `ListingLocationSchemaTest` is its guard.
- **Every listing form now has a location fieldset** — select `fieldset.listing-form-details`, never a
  bare `fieldset` (four tests silently matched the new one).
- **Migrate before or with the code** (`Version20261211214307`); rolling it back drops every area.

**Search near** ([ADR-0040](./docs/adr/0040-search-near-a-snapped-centre-and-a-fixed-radius-haversine-in-the-one-fragment.md)):

- **Three snaps must agree** — `Location` (write), `Near` (read; `NearMirrorTest`) and
  `search_controller.js`'s `snapped()` (`SearchUiScanTest`). Change the grid in all three in one PR.
- **The JS snap is the only guard between a GPS fix and the address bar.** Every coordinate write is
  `this.snapped(position.coords.…)`; no `toFixed(6)`, no `watchPosition`, no storage (the scan).
- **Never `acos`/`asin` in the near clause** — float noise past 1 is SQLSTATE 2201F (a 500). Compare
  haversines; the bound is computed in PHP. Never a longitude `BETWEEN` (breaks at the antimeridian).
- **`near` takes no default** in `FilterRequest::parse()`, `AlertCriteria::fromQuery()`,
  `BrowseListings` and `SubscribeToSearch` — a forgotten caller must fail, not match broader.
- **`near` is last in `toQuery()` and absent when absent** — emitting `near: []` or moving it changes
  every stored `criteria_key` (duplicate alerts). `pausedReason()`'s `match` has no default: a new
  `droppedFrom()` kind needs its arm, or `/alerts` 500s.
- **A new filter-carrying link on `/browse` uses `carried`** (one Twig variable); "Clear filters"
  carries nothing. `BrowseNearPageTest` scans every `href`.
- **`option[selected]` on `/browse` now includes the radius select** (25 by default) — scope selectors
  to the control you mean (`#search-price-currency`).
- **`[hidden]` needs `display: none !important` in `_base.scss`** — `button { display: inline-flex }`
  beats the browser's own rule, so a `hidden` control showed with JS off (found by hand-check, not the
  suite: no in-process test computes CSS). `PublicLayoutTest` pins the rule; never drop `!important`.
- **Benchmark locations come from `crc32b`, never `mt_rand`** — drawing from the stream would change
  B1–B9 for a seed.

**Editorial** ([ADR-0041](./docs/adr/0041-editorial-context-one-article-with-a-kind-frozen-first-published-date-and-slug-markdown-in-infrastructure.md)):

- **Editorial imports nothing from another context** — no port, no foreign VO, no lock
  (`EditorialIsolationTest`). Articles link to Editorial's own gear list (ADR-0045).
- **The lifecycle is a third copy — never share it.** No gate (every field required at birth), and
  `published_at` is set **once**: a republish after a typo fix must not bump an old story up `/news`.
- **E-10 keys on "ever published" (`publishedAt !== null`), never on the status**, and refuses before
  any assignment. A published slug is forever — a URL fix means a new article.
- **A taken slug is refused, never suffixed.** `isSlugTaken()` is the pre-check; the unique index
  decides; a violation closes the EM, so every admin page re-renders from `DbalArticles`, never the EM.
- **The slug-taken wording lives in `ArticleSlugTaken::in()`, once** — General's label is "Article",
  so "another Article article" was the naive message. Don't rebuild it in the controller.
- **`article_markdown` is the only `is_safe` output under `templates/editorial/`**; `|raw` and
  `autoescape false` there fail `EditorialIsolationTest`. Its config is E-13: `html_input: strip` (not
  `escape`), `allow_unsafe_links: false`, images as alt text (renderer above core's priority),
  `ExternalLinkExtension` with `rel="noopener"` only — no `nofollow`, no new window. Any change or
  `league/commonmark` upgrade re-runs `ArticleMarkdownTest`.
- **CommonMark emits `rel` before `href`** (`<a rel="noopener" href=…>`) — match the attribute, not
  the order. A `<javascript:…>` autolink renders with **no** `href`; assert no `href` carries the
  scheme, not that the text is gone.
- **The slug is parsed and must equal its canonical form before any statement** — upper-case, padded
  or malformed is the same 404 with zero queries. No route `requirements`.
- **Removing `#[IsGranted]` alone survives** — `access_control ^/admin(/|$)` still guards. A test of
  "the admin wall" must remove both locks (mutation (w)).
- **An ordering test needs a fixture the wrong order would break** — brands published in alphabetical
  order made date order and title order agree, so mutation (s) survived until the fixture was inverted.
- **`editorial_article` holds no personal data** (no author column) — not on the erasure list.
- **Migrate before or with the code** (`Version20261220193949`); until then the four sections and
  `/admin/articles` are 500s.

**The gear list** ([ADR-0045](./docs/adr/0045-gear-reference-a-curated-brand-and-model-list-in-editorial-matched-by-name-on-read.md)):

- **`MatchKey` is the only "same name" rule, and it is persisted.** Never repeat it in SQL; changing it needs
  a backfill migration in the same PR (`MatchKeyTest` pins literals). It is not `AttributeLabel::key()`.
- **Suggestions find the fields by code** (`brand` choice + `model` text). A recode or a new root without both
  switches them off silently; `/admin/gear/unmatched` names each **root** that lacks either, and nothing else does.
- **`subjects`' JSON keys are frozen** and named in SQL (`DbalGear::articlesAbout()`, `anyAbout()`); match with `@>`,
  never jsonb's `?` (PDO reads it as a placeholder).
- **Revise replaces subjects; blank "About" clears them** — `ReviseArticle::$brandIds`/`$modelIds` have no default.
- **A listing matches by what it shows**: work from the rendered details, so a dormant Brand drops out and a stale
  one stays. `gearAttributes()` returns **archived options too** — the unmatched page filters them itself.
- **Suggest, never restrict**: no "unknown model" refusal, no select. `modelSuggestions` is not a LiveProp.
- **A BOM before a quoted first cell keeps its quotes in `fgetcsv`** — skip the BOM on the stream first.

**Moderation** ([ADR-0042](./docs/adr/0042-moderation-a-roles-act-beside-ownerships-a-taken-down-state-a-moderator-never-makes-anything-public.md)):

- **A moderator never makes anything public.** Reinstate is `TakenDown → Withdrawn`; never add an admin
  publish (it skips the seller's gate, starts a new 30-day life and mails alert subscribers). Mutation (h).
- **A moderated listing is written by `saveModeration()` (a CAS on the loaded status), never `save()`** —
  `save()` would revert a seller's Details edit committed between the admin's load and write (AC-14a).
  Known ceiling (`ponytail:`): a seller's publish/withdraw loaded before the take-down and flushed after
  it overwrites `taken_down` — a `version` on `listing_listing` is the fix.
- **Every owner write path must keep L-37/D-24**: `publish()` refuses `TakenDown`, `withdraw()` is a
  no-op on it. A new door (an API, an import) that sets status directly launders a take-down.
- **Add `taken_down_by` before a second `ROLE_ADMIN` is granted** (ADR-0042 D4).
- **Never `kind` as a controller variable in an admin template** — `admin/layout.html.twig` `set`s its own
  `kind` (the raw query value) in the shared context, which overwrites yours (`placeKind` on `/admin/places`).
- **A new table with a `listing_id` belongs in `DoctrineListingRepository::remove()`** — `DeleteListingTest` finds tables
  by that column and fails until the fixture has a row in it. Lock the row **first**, delete the listing **last**.
- **Never drop `lockRow()`'s refusal from `writeValues()`**: an `UPDATE` of a deleted listing is silent, and the values
  inserted after it block C-25/C-26 for good, with nothing in the admin to clear them.
- Admin lists drop bad filters (`query->all()`, `tryFrom`), clamp `page` to 1…10 000, and are one
  statement each; only `forAdmin*`/`DbalAdminListings` select `owner_id`/`seller_id` for display.

**Account administration** ([ADR-0043](./docs/adr/0043-account-administration-on-the-web-roles-stay-on-the-console-an-account-may-be-born-without-a-credential.md)):

- **Never put stored user data inside a command a page offers to paste.** `FILTER_VALIDATE_EMAIL`
  accepts `` a`id`b@x.com `` and `a$HOME@x.com`, and anyone can register one; Twig escapes HTML, not
  shell. The account page shows `grant-role <email> ROLE_ADMIN` (found by `/verify`).
- **No role edit on the web** — `ROLE_ADMIN` is granted only from the console (ADR-0005). A role
  control fails `AdminUsersTest`'s template scan (mutation (f)).
- **I-27 is narrowed: an admin-created account holds no credential** (I-30). Code that assumes a
  `User` has a password *or* a Google identity is wrong for those rows until the person sets one.
- **The admin's password link calls `RequestPasswordResetHandler` directly** — it skips the public
  per-IP limiter but **still meets I-21** (3/h per account): a fourth is an error flash, not a 500.
- **The show/list SQL never selects `password_hash` or `oauth_identities`** — derive booleans in SQL
  (`AdminUsersTest` asserts the recorded SQL, mutation (d)).
- **A lost race at `uniq_identity_user_email` closes the EM** — the create page re-renders from the
  submitted form only; never `refresh`/`flush` after it (mutation (e)).

**Erasure** ([ADR-0044](./docs/adr/0044-erasure-identity-orchestrates-each-context-deletes-what-it-holds-the-account-row-last.md);
runbook docs/infrastructure.md §*GDPR erasure*):

- **A new table fails `ErasureCompletenessTest` until it is classified.** If it can hold anything about a person,
  delete it in its context's `PersonalDataHolder` *and* give Ann a row in the fixture; only otherwise add it to
  `HOLDS_NO_PERSON`. A new **column** holding a person in an exempt table is caught by nothing.
- **It classifies tables, not message types.** `messenger_messages` also holds `MatchSearchAlerts`, which carries
  the seller's id and stays in `failed` forever (found by `/verify`). A new queued message that names a person
  must be findable by their id or address, and gets a queued + `failed` copy in the fixture.
- **A refusal test counts the person's content, not only the account** — with the confirmation checked after the
  holders, everything was gone, the answer was 422 and the tests were green.
- **Table names in a holder are literals**, or `IdentityIsolationTest`'s scan cannot see them.
- **A write racing an erase leaves an orphan a re-run cannot reach** (404). An orphaned published listing aborts
  every renewal-reminder run: run the runbook's orphan query after an erase.
- **Delete what is found through a row before that row; `identity_user` last.** Never an event, never one
  transaction across contexts, never the account first.
- **`DbalQueuedMail` is coupled to Messenger's `PhpSerializer`** (slash-escaped, base64 when not UTF-8). A
  serializer change must change it; `QueuedMailTest` writes through the real transports.
- **Dropping `prelaunch_signup` must drop its line in `DoctrineUserRepository::erase()`**, or every erase is a 500.
- **Backups are not reached**: after restoring a dump, erase again whoever was erased since it was taken.

**Error tracking** ([ADR-0013](./docs/adr/0013-error-tracking-hosted-sentry-one-capture-path.md); runbook in [docs/infrastructure.md](./docs/infrastructure.md)
§*Sentry (runbook)*):

- **Anything logged at `error` or above leaves the box, on any channel, after scrubbing. The
  scrubber (`SentryEventScrubber`, `before_send`) is the second line, not the first** — code must
  still never log an address, token or secret.
- One capture path: the Monolog `Sentry\Monolog\Handler`. The bundle's error/Messenger listeners
  stay **off** (duplicate events, two places to get privacy wrong). Don't add a `captureException()`.
- Log context arrives at **`extra['monolog.context']`**, not the event's top level — assert and
  scrub there. Retries (`warning`) are never reported; exhausted failures (`critical`) are.
- Tests read events from `RecordingSentryTransport`; the DSN in `.env.test` is `.invalid` so nothing
  can send. Prove a Sentry test bites by removing the handler or rule and watching it fail.

## SDLC

Lean solo Spec-Driven Development. Loop: **`/plan` → `/implement` → `/verify`.** Every feature gets a
short spec in `docs/specs/<feature>/`. Details: [docs/sdlc.md](./docs/sdlc.md). Agents/commands:
[docs/tooling.md](./docs/tooling.md).

**Branching:** GitHub Flow — `feature/<name>` (or `fix/<name>`) → PR → squash-merge to protected
`main` → build image → **manual-gated** deploy. Never `git pull` on prod. See [docs/cicd.md](./docs/cicd.md).

## Documentation duties

When behaviour changes, update: this file (if a convention/command changed), the relevant ADR (if a
decision changed), and [FORboehpyk.md](./FORboehpyk.md) (the running plain-language project story —
capture bugs hit and lessons, per the owner's standing rule).

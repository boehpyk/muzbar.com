# Muzbar Roadmap — Phased, Gated Build

The PRD's three build phases, decomposed into step-by-step milestones for solo, spec-driven work.
Each phase **ends in a validation gate** tied to a PRD success metric or suggested validation — you do
not enter the next phase until its gate is green. Gates are where a solo dev catches a wrong
foundation before building three phases on top of it.

Legend: each milestone is a `/plan → /implement → /verify` cycle (see [sdlc.md](./sdlc.md)).

---

## Phase 0 — Foundation & scaffolding *(new; precedes PRD Phase 1)*

Stand up the skeleton the SDLC assumes. No product features yet.

- [x] Symfony 7 app under `src/`, hexagonal folders (`Domain/`, `Application/`, `Infrastructure/`),
      Deptrac config expressing the layer rules.
- [x] Docker: `docker-compose.yml` (prod) + `docker-compose.dev.yml` (dev), PHP 8.4-FPM multi-stage
      Dockerfile, nginx, postgres, redis — footgun guards applied (ADR-0003 / infrastructure.md).
- [x] Quality tooling: php-cs-fixer, PHPStan max (+ symfony/doctrine extensions), PHPUnit + Foundry +
      DAMA, Makefile (`up.dev`, `console`, `migrate`, `cs`, `stan`, `deptrac`, `test`, `check`,
      `db.dump`), tracked git hooks (`scripts/git-hooks`, `core.hooksPath`).
- [x] Test environment: `APP_ENV=test`, dedicated `muzbar_test` DB (never the dev DB), `.env.test`,
      DAMA transactional rollback; `make test` provisions/migrates it against the test env.
      Isolation comes from `when@test: dbal.dbname_suffix` in `config/packages/doctrine.yaml` — **not**
      from a `DATABASE_URL` in `.env.test`, which would defeat it (see the note in that file).
- [ ] `.claude/` agents, commands, hooks, skills per [tooling.md](./tooling.md).
      *Partial:* 6 agents, 5 commands, 3 skills are in place; the Claude Code hooks
      (`pre-write-guard`, `post-implement-check`) are **not** configured in `.claude/settings*.json`.
      (The *git* hooks — `pre-commit`, `commit-msg` — are done, under Quality tooling above.)
- [x] GitHub Actions CI (lint + stan + deptrac + test) + deploy workflow ([cicd.md](./cicd.md)).
- [x] Health endpoints (`/health/live`, `/health/ready`) — `/health/ready` probes Postgres + Redis and
      returns 503 when either is down (never a bare `return 'ok'`).
- [x] Umami analytics — muzbar is registered as a site on the shared VDS instance (no container to
      deploy). The `<script>` snippet itself still has nowhere to live: `templates/base.html.twig` is
      the untouched Symfony skeleton default and nothing user-facing renders yet. It lands with the
      first public layout, taking the site ID / script URL as config (infrastructure.md §Analytics).
- [ ] Sentry error tracking — **deferred by decision (2026-07-25)**, not an oversight.
      infrastructure.md calls it "Phase 0/1, cheap insurance for a solo dev"; the natural moment is the
      first user-facing flow (the Identity slices), which is when a silent 500 starts costing a signup.
      *2026-11-13:* `identity-password-changed-notification` adds a second silent async failure class —
      a lost security notice has no compensating action, so its `error` log is the only signal.
- **Gate — MET** (merged in #1, hardened by #3–#6, 2026-07-23 → 07-24): CI green, `make check` passes,
  the VDS deploy succeeds and `https://muzbar.com/health/ready` returns 200 with Postgres + Redis
  probed. *Caveat:* the "hello" slice is `HealthController` — an Infrastructure endpoint, not a Domain
  slice; `Domain/Shared/` is still empty. The first real Domain code lands in Phase 1.

> **Phase 0 carry-over into Phase 1** (neither blocks the gate, but neither may be forgotten):
>
> 1. The two Claude Code hooks from [tooling.md](./tooling.md) — `pre-write-guard` (Domain purity) and
>    `post-implement-check`. Worth wiring *before* the Identity slices: `pre-write-guard` is exactly
>    the guard that catches a stray `use Symfony\...` in the `User` aggregate.
>    **Still outstanding after slice 1.** Largely mitigated: `deptrac.yaml` declares a catch-all
>    `Vendor` layer (anything outside `App\`, excluding PHP built-ins) and enables the `use` emitter,
>    and `make deptrac` runs `--fail-on-uncovered` — so *any* stray vendor import in `Domain/` fails
>    `make check`, even an unused one (proven, not assumed). The hook would still catch it earlier — at
>    write time rather than at commit time.
> 2. ~~Sentry, deliberately deferred to the first Identity slice (see above).~~
>    **CLOSED 2026-11-13** by `observability-sentry` ([ADR-0013](./adr/0013-error-tracking-hosted-sentry-one-capture-path.md)): one Monolog capture path,
>    scrubbed before send, proven by tests. The DSN is set by the owner at first deploy (task T15).
>    **Remainder CLOSED 2026-11-29** by `ops-queue-age-readiness`: `/health/ready` reports
>    `jobs.messenger.stale` and the deploy fails on a worker that does not stay up (ADR-0010 amendment).
>    The original remainder: crash loops and pre-boot failures never reach Sentry — a worker that
>    dies before the kernel boots, or is simply stopped, still looks like a healthy system. That is
>    owned by the Phase 2 queue-age readiness item (infrastructure.md footgun #7) and the deploy's
>    image check. History below is kept as the record of why it was due.
>    **Now due.** That trigger condition — "the first user-facing flow, which is when a silent 500
>    starts costing a signup" — was met on 2026-07-26 when `/register` and `/login` shipped.
>    **Overdue after slice 2 (2026-07-28), and the argument has changed shape.** Until now the worst
>    case was a 500 somebody eventually notices. `identity-email-verification` adds an *asynchronous*
>    failure path: `IssueVerificationOnUserRegistered` deliberately swallows its own exceptions so a
>    dead mail relay cannot 500 a committed registration, and the Messenger worker's failure
>    transport is a queue nobody looks at. Both are correct designs and both are silent by
>    construction. The log lines exist; nothing reads them. This is now the highest-value
>    `devops` item outstanding — see [ADR-0010](./adr/0010-event-delivery-and-transactional-mail.md).
>    Related and cheaper: `/health/ready` still probes only Postgres and Redis, so **a stopped
>    messenger worker looks exactly like a healthy system.**
>    **Overdue after slice 4 (2026-08-01), and for the first time on work whose *only* symptom of
>    failure is the absence of a symptom.** `identity-challenge-pruning` ships a backlog, a heartbeat
>    and a log line on every run, so the failure is now genuinely *visible* — and nothing yet
>    *notices* it. That is the whole remaining gap, and it is Sentry's.
> 3. **`deploy.yml` never restarts `messenger-worker`.** The deploy runs `docker compose pull app`
>    and `docker compose up -d app nginx`; the worker is in neither list, so it runs whatever image it
>    last had, indefinitely, and the only symptom is behaviour that does not match the source. Found
>    2026-08-01 while costing slice 4's scheduling decision — **a pre-existing bug, not one that slice
>    introduced.** It is also the strongest single argument against adding any second long-running
>    container: a scheduler silently running an *old retention policy* would delete data by a rule
>    nobody currently believes is in force. **Fix this before any future slice adds a `scheduler`
>    service.** Manual workaround in `docs/infrastructure.md`.
>    **FIXED 2026-08-02.** `deploy.yml` now pulls both services, stops the worker for the migration
>    window, starts it last on the new image, and **fails the deploy** if either container is not
>    running the image just released.
>    *This item was first scheduled for the end of Phase 1 and then pulled forward the same day, which
>    is worth recording because the reasoning is reusable.* The deferral looked sound — nothing in
>    Phase 1 adds a second daemon, so the trigger condition stated above stayed unmet. It was wrong
>    because the trigger was the wrong one. Twig mail templates are rendered by `BodyRenderer` at
>    **send** time, and sending happens in the worker; so the danger is not "a second daemon" but
>    **any slice that ships a new mail template** — of which the very next one,
>    `identity-password-changed-notification`, is an example. That slice would have deployed an `app`
>    that queues the message and a worker that cannot render it, failing into a transport nobody
>    reads, and the undelivered mail is the one telling an account-takeover victim their password
>    changed. **The lesson: when deferring a known bug, check what the *next* slice does, not what the
>    stated trigger condition says.** A trigger condition is a guess made before the work that meets
>    it.
> 4. **CLOSED 2026-11-29 by decision — nothing is pruned** (ADR-0010 amendment, `ops-queue-age-readiness`):
>    `async` rows are deleted on ack, so growth *is* the stopped worker now reported; `failed` rows are
>    the undelivered mail and the only input to `retry`. Original note:
>    **`messenger_messages` and the `failed` queue still grow without bound.** They are Messenger's
>    tables with Messenger's semantics, and `identity-challenge-pruning` deliberately did not acquire
>    them — a job named for `Identity` challenges must not quietly become the system's general
>    garbage collector. Named here so nobody assumes slice 4 covered it. The pruning command is a
>    working pattern to copy, not to extend.

## Phase 1 — Data model, dynamic schema & auth *(PRD Phase 1)*

- [ ] `Identity` context: `User` aggregate, roles, three authenticators (ADR-0005) — email/password
      with **email verification + password reset + login throttling**, Google OAuth, and account
      linking; login/register overlay + intended-action redirect. **Too big for one cycle — sliced:**
  - [x] `identity-user-password-auth` — **DONE 2026-07-26.** `User` aggregate, `Email` /
        `HashedPassword` / `PlainPassword` / `UserId` VOs, `Role` enum, `UserRegistered` /
        `UserEmailVerified` events, `UserRepository` + `PasswordHasher` ports, the first migration
        (`identity_user`), register + form login + logout + `/account`, `login_throttling` on Redis,
        and `muzbar:identity:verify-email`. Established [ADR-0007](./adr/0007-persistence-conventions-for-domain-aggregates.md)
        (persistence conventions) and [ADR-0008](./adr/0008-domain-events-recorded-on-the-aggregate.md)
        (domain events), and amended ADR-0005 to record that the usable-account invariant is modelled
        now and enforced in the next slice.
  - [x] `identity-email-verification` — **DONE 2026-07-28.** The context's **second aggregate**,
        `EmailVerificationRequest`, with `VerificationToken` / `HashedVerificationToken` /
        `EmailVerificationRequestId` VOs, the `EmailVerificationRequested` event, three ports
        (repository, token generator, mailer), a second additive migration, and the verify / sent /
        resend routes with their mail templates. `VerifiedAccountUserChecker` + one `security.yaml`
        line invert the previous slice's AC-24, and **`Domain/Identity/Entity/User.php` is untouched
        in the whole diff** — which was the point.
        Established [ADR-0009](./adr/0009-email-verification-tokens-modelled-in-the-domain.md)
        (the token is domain-modelled, and **`symfonycasts/verify-email-bundle` is not installed**:
        it is stateless, so single use, revocation and auditability are not expressible with it —
        ADR-0005 amended accordingly) and
        [ADR-0010](./adr/0010-event-delivery-and-transactional-mail.md) (sync event dispatch, async
        mail over Messenger + a worker container, no outbox — discharging ADR-0008's watched clause).
        **Owed by this slice:** a pruning job for expired/redeemed requests, and the orphan-row
        question when GDPR erasure is designed (there is deliberately no FK to `identity_user`).
  - [x] `identity-password-reset` — **DONE 2026-07-29.** The context's **third aggregate**,
        `PasswordResetRequest`, with `ResetToken` / `HashedResetToken` / `PasswordResetRequestId`
        VOs, the `PasswordResetRequested` and `UserPasswordChanged` events, three more ports
        (repository, token generator, mailer), a third additive migration, and the
        forgot-password / sent / link-check / reset routes with their mail templates.
        **`symfonycasts/reset-password-bundle` is not installed**
        ([ADR-0011](./adr/0011-password-reset-challenges-modelled-in-the-domain.md), which also
        amends ADR-0005 and ADR-0009). *This line previously named the bundle. It was written in
        Phase 0 as part of a stack survey, and it is corrected rather than quietly outvoted — a
        roadmap line that survives contradicting an accepted ADR is how documentation starts lying.*
        The slice is the **same shape as slice 2 with four rules inverted** — a replay is refused,
        reissuing invalidates outstanding links, the GET mutates nothing, and the two saves go in
        the opposite order — and each inversion carries a call-site comment saying *why*, because
        two files that differ four times without stated reasons is how one of them eventually gets
        "fixed". `User` **is** touched, unlike slice 2: one property, one method, one reader, one
        import, and no more (AC-39). A successful reset also verifies the email, which is what stops
        an unverified account being stranded with no recovery path at all.
        **Owed by this slice:** nothing new — it *adds to* the pruning debt rather than paying it,
        which is why `identity-challenge-pruning` is scheduled next.
  - [x] `identity-challenge-pruning` — **DONE 2026-08-01;
        [ADR-0012](./adr/0012-challenge-retention-and-recurring-background-work.md) accepted.** A
        `muzbar:identity:prune-challenges` console command under **host cron** (hourly), sweeping
        **overdue** rows from both challenge tables (`identity_email_verification_request`,
        `identity_password_reset_request`), plus the orphan-row answer that ADR-0009 decision 4 left
        for GDPR erasure. Scheduled here, before OAuth, because two tables is where this debt stops
        being a footnote.
        *This line previously read "one **Scheduler** task sweeping **expired/redeemed/invalidated**
        rows". Both halves are corrected rather than quietly outvoted, on slice 3's precedent — a
        roadmap line that survives contradicting an accepted ADR is how documentation starts lying.*
        **(a)** `symfony/scheduler` is not installed: it would add a bundle to every kernel that
        boots plus a **second daemon on a system that cannot see the first one**, and the deploy
        pipeline does not currently restart the daemon it already has (see `devops` below).
        Constitution §3's Scheduling row is read as **scoped** by its own `(30-day ad lifecycle)`
        parenthetical — this slice defers to that slice rather than picking a rival technology.
        **(b)** the predicate is **`expires_at` + a per-table retention window (7 days verification,
        30 days reset)** and deliberately never consults `redeemed_at` or `invalidated_at`: the two
        tables' notions of "dead" are inverted by design (ADR-0011 decision 9), so a "dead" predicate
        would be the rejected shared base class re-derived **in SQL**, where no unit test can reach
        it. `expires_at` is a ceiling on every reason a row is finished, so the sweep gets the same
        rows without encoding the disagreement.
        **The observability is the point, not a trimming:** this is the first recurring process here
        whose only failure symptom is silence, so it ships a backlog count that **cannot be faked by
        a job that runs and does nothing**, a Redis heartbeat, and a log line on every run including
        the all-zero ones — rather than adding a fourth "Sentry is overdue" to the risk list.
        **What it actually shipped**, beyond the plan: the first `DELETE` in the repository's
        history, licensed by a rule worth keeping — *an aggregate governs its state transitions, not
        its own non-existence; put in the Domain the part that can be wrong.* The Domain diff is one
        constant and one static per aggregate and nothing else. Two findings came out of it that the
        plan did not predict. **(i)** A dedicated Monolog channel is *not* enough on its own: prod's
        `fingers_crossed` handler buffers an INFO record and discards it, so the AC-20 line would have
        been silently dropped in the one environment it exists for. Verified by removing the
        dedicated handler and watching a green run write **zero bytes**. **(ii)** PHP will not compile
        one test double implementing both repository ports — `nextIdentity()` is covariant and a union
        of the two id types is wider than either — so the type system reaches AC-32's "no shared
        abstraction" conclusion unaided. **Owed by this slice:** nothing. It pays the debt slices 2
        and 3 both recorded, and hands GDPR erasure a written specification rather than a hope.
  - [x] `identity-password-changed-notification` (2026-11-13) — a listener on `UserPasswordChanged`
        mailing "your password was changed on X UTC" with the forgot-password URL. It is how an
        account-takeover victim finds out, **unless the attacker also owns the mailbox** (today the
        only producer is the reset link, mailed to that same address); it becomes decisive once an
        authenticated change-password path exists, and the listener subscribes to the *fact* so that
        path is covered without touching it. **What it shipped:** zero Domain and zero Application
        code — one Infrastructure listener and two templates. A complete event payload made a new
        consequence Infrastructure-only, and no port was added because nothing *inside* the hexagon
        calls it. It met ADR-0010's "revisit the outbox" trigger and declined it (dated amendment).
        **Owed:** it adds a second silent async failure class (a lost notice has no compensating
        action; a template failure in the worker lands in the `failed` transport) — see Sentry.
  - [x] `identity-google-oauth` (2026-11-14) — knpu's `OAuth2PKCEClient` + league's Google provider,
        `OAuthIdentity` VOs inside `User` (jsonb), sub-first recognition, linking by verified email
        (never a duplicate `User`). **Linking to an unverified account discards its password** (I-29,
        the pre-hijack defence); passwords became optional; I-5 deliberately not widened.
        [ADR-0014](./adr/0014-google-sign-in-linked-identities-on-the-user-aggregate.md).
        **Before deploy:** Google Console client + `GOOGLE_CLIENT_ID`/`_SECRET` in the box `.env` —
        the deploy smoke check fails without them.
  - [x] `identity-login-overlay` (2026-11-14) — login overlay (native `<dialog>` + plain JS, **not** a
        Live Component — login must go through the firewall) + intended-action redirect preserved
        across the form, the Google round trip and registration (same session, first sign-in).
        One writer, one validator, `HttpUtils` readers.
        [ADR-0015](./adr/0015-intended-action-redirect-and-login-overlay.md). The google-oauth AC-4
        TODO is closed (`LoginOverlayMarkupTest`). `/profile` is a **placeholder** proving target
        awaiting real profile content.
- [ ] `Catalog` context: `Category` + `Attribute` + `AttributeOption` aggregates with invariants;
      admin CRUD for categories and attribute schemas (FR-1). This is the core DDD exercise.
      **Too big for one cycle — sliced (2026-11-14):**
  - [x] `catalog-category-tree` (2026-11-14) — the `Category` aggregate: hierarchy (parent by id, never an
        association), invariants (no cycles, sibling-unique slug, a depth ceiling), and admin CRUD.
        One aggregate per node on an adjacency list; cycles and depth decided by the aggregate on
        facts read under one tree-wide advisory lock; `ROLE_ADMIN` granted from the console.
        [ADR-0016](./adr/0016-category-tree-per-node-aggregates-under-one-tree-lock.md).
        Passed `/verify` 2026-11-15 in one iteration (reviewer PASS; its 4 MINOR + 1 STYLE fixed the same day).
  - [x] `catalog-attribute-schema` (2026-11-15; passed `/verify` 2026-11-15 in two iterations — int4 cast on 64-bit bounds, `mb_strtolower` lengthening "İ") — `Attribute` +
        `AttributeOption`: four types fixed at definition (choice, integer number with unit and
        bounds, boolean, text), admin CRUD under `/admin/categories/{id}/attributes`.
        [ADR-0017](./adr/0017-attribute-schema-attributes-and-options-as-separate-aggregates.md) +
        ADR-0004/0016 amendments. *The open question this line used to ask is answered the other way:*
        the lean was "value collection", the first draft was a `jsonb` list, and the owner's Q5
        ("no cap — Brand lists run to thousands") plus Q7 (dependent options are coming) made
        `AttributeOption` **its own aggregate**. Hard delete for now (ADR-0004 amendment: soft delete
        and "option in use" guards arrive with the first `listing_attribute_value`). 958 → 1207 tests.
        **Slice 3 inherits (D4):** definitions are stored **once, on the defining category**, any
        category may define them, and nothing is copied down — so inheritance must be a **read-time
        derivation over the lineage**, under the same lock, and a move stays one row (AC-25).
        **C-11 (code unique per defining category) is the rule to widen:** it deliberately allows the
        same code lower in a lineage, which is the natural shape of an override; slice 3 decides
        whether that is an override or a conflict.
        **Dependent options inherit (D14):** no `parent_option_id` yet. When it lands, an option gains
        `?AttributeOptionId $parentOptionId`, `isLabelTaken()` gains a `?parent` argument, and the
        `(attribute_id, label_key)` index is replaced by the slice-1 **two-partial-index pair**
        (`… WHERE (parent_option_id IS NULL)` / `(attribute_id, parent_option_id, label_key) WHERE
        (parent_option_id IS NOT NULL)`) — one plain index would not do, because NULLs are distinct.
  - [x] `catalog-schema-inheritance` (2026-11-16; passed `/verify` 2026-11-16 in two iterations — AC-7's isolation scan was an empty file) — a category's **effective
        schema** is its own attributes plus every ancestor's, **derived at read time over the lineage,
        never stored** (C-22): relabelling on a parent writes one row, a move is still one row.
        **No overrides:** an attribute code appears at most once along any branch (C-21); sibling
        branches may reuse one. C-21 has no index — the aggregates decide it on facts read under the
        tree lock, through **three doors** (define, recode on `Attribute`; move on `Category`, C-5's
        shape exactly). C-11 is its same-category case; `isCodeTaken()` is gone. Admin page shows
        "Defined here" + "Inherited". No migration: **before deploy, run the one-off D10 query**
        ([infrastructure.md](./infrastructure.md) §*Catalog: one-off pre-deploy check*).
        [ADR-0018](./adr/0018-schema-inheritance-derived-along-the-lineage-codes-unique-per-branch.md)
        + ADR-0016/0017 amendments. 1207 → 1283 tests.
- [ ] `Listing` context (skeleton): `Listing` aggregate + `listing_attribute_value` model and the
      hot-column promotion mechanism (ADR-0004). No search/wizard UI yet.
      **Inherits from `catalog-schema-inheritance` (ADR-0018 decision 8 / plan D11) — design these
      here, not later:**
      1. **A move changes the effective schema of every listing in the subtree** — values for
         attributes that leave it, required attributes that arrive. The guard (or archive rule) goes
         in **`EditCategoryHandler`, beside C-21**: the move is the *second* accretion point, as
         `DeleteCategoryHandler` is for deletion. Under the tree lock, like every Catalog write.
      2. **A new required attribute on a parent makes existing listings below it incomplete.**
         `Listing` decides when "required" bites (likely at the listing's next edit, not
         retroactively).
      3. **Deleting a parent's attribute** is ADR-0004's soft delete (and its "option in use" guard),
         already handed over by the ADR-0004 amendment.
      4. **The effective-schema query for other contexts** (an `EffectiveSchema` type, or a read
         port) is designed with the listing form. Today only the admin read model
         `DbalAttributeSchema::effectiveFor()` computes it.

      **Too big for one cycle — sliced (2026-11-16).** Rule for every slice: **prod is consistent
      after each deploy on its own.** A slice that creates a new way for Catalog edits to strand
      listing data ships the guard for it too, failing closed (refuse) if the proper rule comes later.
  - [x] `listing-draft` (2026-11-17; passed `/verify` 2026-11-17 in two iterations — title/description accepted NUL and invalid UTF-8) — the `Listing` aggregate with no attribute values: `ListingId`, seller
        `UserId`, `CategoryId`, title, description, price; one status, `Draft`. Table
        `listing_listing`. "Sell Gear" link (ADR-0015 overlay-trigger shape) → `/sell` create, plus
        list/edit of the seller's own drafts. **First cross-context dependency:** Listing asks
        "does this category exist?" through its *own* port, adapter reads Catalog; a
        `ListingIsolationTest` copied from `CatalogIsolationTest`. **Guard it must ship:**
        `DeleteCategoryHandler`'s third guard (after C-7, C-13) — a category with listings cannot be
        deleted. Moves stay harmless: no values exist yet.
        *Owner decisions (2026-11-16):* **currency per listing** (price = amount in minor units +
        ISO 4217 code; Phase 2 must then decide how price facets/sorting work across currencies).
        **Listings only on leaf categories** — which opens two more doors that must ship guarded in
        this slice: creating a child under a category with listings, and moving a category under one
        with listings, are both refused (they would turn a listed-on leaf into a non-leaf).
        **Shipped:** L-2 decided by `Listing` inside `Categories::holdSteady()` (the tree lock's new
        **shared** mode); C-23 (delete) and C-24 (create-under, move-under) in Catalog's handlers
        under the exclusive lock; price as integer minor units, `USD`/`EUR`/`SEK`/`UAH` *(`UAH` removed 2026-11-23, ADR-0019 amendment)*.
        [ADR-0019](./adr/0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md)
        + ADR-0007/0016 amendments. 1436 tests.
  - [x] `listing-attribute-values` (2026-11-18; **passed `/verify` 2026-11-20 first time**) — the value layer (ADR-0004 §2): `listing_attribute_value` with
        typed columns and the generic `(attribute_id, option_id)`-style indexes, values owned by the
        `Listing` aggregate. Catalog exposes **`EffectiveSchema`** (D11.4) to other contexts; Listing
        consumes it through its own port. The draft edit form gains a **server-rendered** attribute
        section built from the effective schema — not the Live Component wizard (Phase 2), but it *is*
        the gate's "dynamic form-render path". Values validated per type (option belongs to the
        attribute, number within rules). `required` is **not** enforced on drafts.
        **Guards it must ship (fail closed):** delete-attribute and remove-option refused while in use
        by any listing (expires ADR-0004 amendment 1, by refusal rather than soft delete); a move
        refused when the subtree holds any listing values (D11.1, in `EditCategoryHandler` beside C-21).
        **Shipped:** values are **parts** of `Listing` (ADR-0017's test, opposite answer), held as an
        immutable `AttributeValues`; `DoctrineListingRepository::save()` is their only writer
        (delete-and-reinsert into the unmapped `listing_attribute_value`), a `postLoad` listener
        hydrates them. `Categories::schemaOf()` is the `EffectiveSchema` of D11.4, a fact true only
        inside `holdSteady()`; `revise()` reads the raw input against it (L-6 → L-2 → L-10 → L-9 →
        assign). C-25/C-26/C-27 through Catalog's new `AttributeUsage` port and
        `CategoryUsage::hasAttributeValues()`, under `exclusively()`.
        [ADR-0020](./adr/0020-attribute-values-parts-of-listing-validated-against-catalog-schema-guarded-by-refusal.md)
        + ADR-0004/0007/0016/0018/0019 amendments. All fourteen AC-28 mutations bit. 1436 → 1637 tests.
  - [x] `listing-publish` (2026-11-21; **passed `/verify` 2026-11-21 first time**) — `Draft → Published` (+ `Withdrawn`). **D11.2 answered here: "required"
        and current number rules bite at publish and at every later edit, never retroactively** — so
        a new required attribute, or narrowed bounds, makes a listing incomplete only when its owner
        next touches it. Public page `/listings/{id}` for published listings only, no seller email
        (PRD §6 privacy). `ListingPublished` event, no listener yet. No expiry — that is Phase 2's
        30-day lifecycle.
        **Shipped:** the lifecycle is a state machine inside `Listing` (L-12: `Draft → Published`,
        `Published ⇄ Withdrawn`, nothing returns to `Draft`); L-13 (complete against the schema
        current *at that write*) checked by `publish()` and by `revise()` only while published — so
        "never retroactive" is a consequence, not a mechanism; L-14 (publish re-checks leaf and
        stored values unconditionally); L-15 (a published listing cannot be re-filed); L-16
        (`published_at`, kept on withdraw). "Save and publish" is a flag on `ReviseListing` — one
        transaction; `ListingPublished` released inside `holdSteady()`, **dispatched after it
        returns** (after commit, not merely after save). Public page reads with `status =
        'published'` in SQL and **never selects `seller_id`**; option labels fetched only for stored
        ids (≤ 5 queries). Catalog's guards confirmed **status-blind** (ADR-0019's watch item
        discharged). Routes and `DbalSellerDrafts` keep their names (Q8); the page is "Your listings".
        [ADR-0021](./adr/0021-listing-lifecycle-in-the-aggregate-completeness-on-public-writes-dispatch-after-commit.md)
        + ADR-0008/0018/0019/0020 amendments. All fifteen AC-28 mutations bit. 1637 → 1743 tests.
  - [x] `uuid-id-trait` *(immediately after `listing-publish` — plan Q7)* — `refactor/uuid-id-trait`:
        **eleven** copies of the id value-object shape (ADR-0009; plan Risk 4), Listing's
        `SellerId`/`CategoryId`/`AttributeId`/`AttributeOptionId` included; one trait, touching
        Identity, Catalog and Listing, its own mechanical all-green slice. ADR-0020 asked for it
        *before* `listing-publish` to stop the count growing; that slice added no copy, so it moved
        to just after.
        **Shipped (2026-11-21):** `App\Domain\Shared\ValueObject\UuidIdShape`, used by all eleven;
        `self` in a trait resolves to the using class, so every cross-type `equals()` is still a
        `TypeError` (`UuidIdShapeTest`, an 11-case ring). Each id keeps its own exception through a
        `malformed()` hook. The two challenge ids had drifted (no `D`) and now refuse a trailing
        newline — the one behaviour change. The nine DBAL id types are deferred until a fix would
        have to be made nine times. ADR-0009 amendment; no new ADR. 1746 → 1759 tests.
  - [x] `listing-schema-drift` (2026-11-21; **passed `/verify` 2026-11-22 first time** — 3 MINORs fixed anyway, chiefly `keep` built from choice values only; six hand-checks in Chromium green) *(taken before the gate)* — replaces slice 2's
        refusals with ADR-0004's real rules: soft-delete attributes/options (`archived_at`, hidden
        from forms, values retained — and decide whether an archived code still blocks C-21), and a
        move that is allowed, retaining values whose attribute left the schema but hiding them.
        **Shipped:** archive/restore as transitions on `Attribute` and `AttributeOption` (C-28),
        separate from hard delete, which survives for unused rows (C-25/C-26 now guard only that, and
        count dormant values). **An archived name stays reserved** (C-29) — so it *does* still block
        C-21 and C-17, and restore takes no facts. C-18 counts active options
        (`countActiveForAttribute()`). `schemaOf()` and `effectiveFor()` are active-only;
        `optionLabels()` is not. A value whose attribute is not in force is **dormant** (L-17: kept by
        revise, dropped by re-file, read by no rule, never stored as a flag); one naming an archived
        option is **stale** (shown, refused at the next write and at publish — L-14 narrowed).
        **C-27 retired** with `CategoryUsage::hasAttributeValues()`. Migration: two nullable
        `timestamptz(0)` columns, no backfill, no index. Seller form shows a stale option selected as
        "… (no longer offered)".
        [ADR-0022](./adr/0022-schema-drift-archive-reserved-names-dormant-values.md)
        + ADR-0004/0016/0017/0018/0020/0021 amendments. All fifteen AC-23 mutations bit. 1759 → 1883 tests.
  - [x] `phase1-gate` *(2026-11-22: `SchemaMutationGateTest` + the restore rehearsal, logged in
        docs/infrastructure.md §*Rehearsal log*)* — the Schema-Mutation PoC as a test (define "Fretboard Wood" through the admin
        handlers → it renders on the draft form → a facet count `GROUP BY option_id` over the value
        layer returns it, with `EXPLAIN` on the generic index, existing rows untouched) **plus** the
        restore-from-backup rehearsal on the box. **The facet count must speak "active"**
        (`listing-schema-drift` plan Risk 3, ADR-0022): scope it to the browsed subtree and
        `status = 'published'`, offer only active-schema attributes, and join options
        `AND archived_at IS NULL` — a bare `GROUP BY option_id` counts dormant values, stale values and
        archived attributes. The `EXPLAIN` is taken on **that** query.
      **Dropped from this item: the hot-column promotion mechanism.** ADR-0004 says start with zero
      promoted columns and promote only when the Phase 2 benchmark demands it; a mapping with zero
      entries is scaffolding. It moves to the Phase 2 latency gate, where the measurement lives.
- **Gate — Schema-Mutation PoC** (PRD validation #2): add a new attribute (e.g. "Fretboard Wood") via
      the admin UI and confirm it propagates to the dynamic form-render path and to a facet query
      **without corrupting existing listing rows**. Restore-from-backup rehearsed once.
      **MET 2026-11-22** — `SchemaMutationGateTest` (ADR-0004 amendment 2026-11-22) and the restore
      rehearsal on the box (pg_restore exit 0, counts identical, both schema checks exit 0).

## Phase 2 — Faceted search & listing marketplace *(PRD Phase 2)*

**Sliced 2026-11-22.** Same rule as Phase 1's Listing slices: **prod is consistent after each deploy
on its own** — no port without a consumer (a `SearchPort` with no page is scaffolding, `phase1-gate`
Q4's verdict on API keys), no mail without the readiness check that notices it is not leaving, no
public state that a later slice must repair. Order is by dependency; the wizard (6) and the contact
slices (7–9) have none on search and may be pulled forward. `/` stays the coming-soon stub throughout —
launch is not a Phase 2 item.

- [x] `Search` context — **too big for one cycle, sliced:** *(closed 2026-11-28 — slices 1–4 done, the UI over them is item 7; what still touches Search is item 14's id filter on `SearchPort` and the item 15 benchmark re-run)*
  - [x] 1. `search-browse` — the `Search` context's first slice: `SearchPort` + `FacetedQuery` VO (in
        Search's own words — local id copies, ADR-0019) + the Postgres adapter, for **category subtree +
        choice and boolean facets + counts + paging, newest first**, published listings only. Consumer:
        a minimal, unstyled, JS-free `GET` browse page (facets as a plain form) — the page is what
        makes the port deployable. **Carry-overs from `phase1-gate`:** (1) lift
        `SchemaMutationGateTest::FACET_COUNT` **and its AC-6…AC-11 fixture** into the adapter — the
        fixture is what proves the four "active" clauses (subtree, published, active-schema
        attribute, `archived_at IS NULL` option); (2) **decide how `Search` reads Catalog's and
        Listing's tables** — a read-only projection context (ADR-0019 amendment: the fifth crossing,
        formalised) or composition through ports with id lists. New ADR. `FacetedQuery` parsing is a
        trust boundary: unknown attribute/option ids are dropped, never a 500.
  - [x] 2. `search-range-facets` (2026-11-23) — number attributes as min/max ranges (against `NumberRules`), and
        **price**. Owes the decision `listing-draft` deferred: **price across currencies** (filter and
        sort only within one chosen currency, or convert — and from what rate source). Owner decision
        in the plan, not in the adapter.
        **Shipped:** number facets with unit, count and observed range (disjunctive, in the existing
        count statement); `r[<id>][min|max]` ranges, swapped when inverted; **S-12** — `NumberRules`
        never clamp a read; price **within one chosen currency** (ADR-0024, option A), whole units →
        minor units in the Domain; Search-local `Currency` mirror + `CurrencyMirrorTest`. `UAH` left
        Listing's allow-list (owner), sell default `EUR`, pre-deploy row check. All 23 AC-25
        mutations bit; 2158 tests. ADR-0024 + ADR-0019/0023 amendments.
  - [x] 3. `search-full-text` — FTS + `pg_trgm` on title/description (ADR-0002): `unaccent` on
        **both** sides via one SQL function used by the write and the read, the **tsquery sanitizer**
        (strips every operator, `:*` on the last token only — security-critical, Constitution §8),
        trigram fallback only when FTS returns too few rows, RRF if ranks combine. Migration adds the
        extensions — `muzbar_test` and the box both, so check the `postgres:16-alpine` contrib set and
        the migration role's rights before planning.
        **Shipped:** `q` on `/browse` — a Search-owned `search_listing_text` kept by a trigger on
        `listing_listing` (ADR-0025, replaces ADR-0023 fence 5), one fold (`search_fold()`) for write
        and read, the query built by `plainto_tsquery` inside `search_tsquery()` (a PHP-sanitize-then-
        `to_tsquery` design was measured injectable: `unaccent` turns `ʼ` into `'`), `simple`,
        trigram on the title only when the exact match finds nothing, newest first, no RRF. All 21
        AC-21 mutations bit (three after strengthening — (j)'s union form at `/verify`); 2323 tests. ADR-0025 + ADR-0002/0009/0023
        amendments.
  - [x] 4. `search-benchmark` — **taken early on purpose**, before any UI is built on the query: a
        seeding command (10k+ listings over a realistic tree and Brand-sized option lists), `ANALYZE`,
        `EXPLAIN` without planner switches (carry-over 3), and a 50-concurrent load run. **Index tuning
        and hot-column promotion (ADR-0004) happen here or not at all.** The phase gate re-runs it on
        the final query; this slice exists so the gate is a confirmation, not a discovery.
        **Carry-over from `search-browse`'s `/verify` (2026-11-22): `/browse` has no rate limit.**
        Statements are bounded (≤ 5 + k, k ≤ 20) but cost is not — 20 selected facets at the root
        category is up to 25 statements, each count joining every published listing with up to 19
        `EXISTS`. Measure that worst case under the load run; if it hurts, add a per-IP limiter on
        the `cache.rate_limiter` pool (and to `ClearsRateLimiters`' list), or decide it is fine.
        **Done 2026-11-25** ([ADR-0026](./adr/0026-search-latency-proven-on-a-seeded-benchmark-database-on-the-box.md)). Box, 10 000 published: service p95 40–102 ms
        (B1–B8); 50 closed-loop clients **FAIL, CPU-bound** (p95 0.6–1.4 s at ~85 % of what 4 cores
        serve; slowest statement 57.5 ms; a 12-child FPM pool was 2 % slower). Owner re-read the
        budget as **10 req/s arriving** (ADR-0026 amendment). **AC-10 met 2026-11-28:** the 10 req/s box
        re-run **PASSED** (B1–B8 p95 46–97 ms, 0 dropped; image `fedc5f8`). No index, no
        promoted column. B9 (20 selections) is planner-bound — 1.4 s in `bind` — so **`/browse` is
        rate-limited, 30/min per IP**.
- [x] 5. `public-styles` *(before the public search UI — `listing-publish` plan Q7)* — the public SCSS
      pipeline (ADR-0006): `sass-bundle`, `public.css`, tokens, and the **first public layout** — which
      is also where the **Umami snippet** finally lands (Phase 0 left it with nowhere to live). The sell
      pages, the listing page and the browse page ship as unstyled semantic markup with stable class
      names until then, so styling is purely additive.
      **Done 2026-11-26.** sass-bundle (Dart Sass 1.69.7), `public.scss` + plain-CSS `tokens.css`,
      `base.html.twig` as the public layout, `admin/layout.html.twig` opting admin out, Umami behind
      two optional env vars (ADR-0003/0006 amendments). Found on the way: **prod had never served an
      asset** (the image never ran `asset-map:compile`) — the image now compiles and asserts, and
      the deploy smoke check fetches the stylesheet. Not done here: admin styling (below).
- [x] 6. `listing-wizard` — morphing single-page listing form as a **Symfony UX Live Component**:
      selecting a category reshapes the lower form (parametric dropdowns) without a reload or data loss
      (US-1, UX §). Replaces the server-rendered Details section; the POST still re-reads
      `schemaOf()` under `holdSteady()` and a drift only refuses (ADR-0019). Dependent options (D14,
      `parent_option_id`) are **not** in scope unless the owner pulls them in.
      **Done 2026-11-27** ([ADR-0027](./adr/0027-symfony-ux-under-assetmapper-live-component-renders-controller-writes.md)
      + ADR-0019/0020/0021 amendments). `ListingForm` (symfony/ux-live-component 3.8.1, Stimulus
      3.2.2, live controller `fetch: lazy`) **renders and never writes** — no `#[LiveAction]`, a scan
      proves it; every save is still the page's JS-free POST. **L-7 amended:** `draft()` reads details
      at birth by L-9, so `/sell` can draft, fill and publish in one transaction. A hidden
      `details_for` tells the POST which category the Details on the page were rendered for; it
      publishes only when that equals the submitted category. The image `ls`-asserts the Stimulus and
      live-controller files and `deploy.yml` fetches the live controller. Dependent options (D14)
      still not in scope.
- [x] 7. `search-ui` — the public faceted search UI over slices 1–3 (US-2, FR-3): category-driven
      facets that update with the selection, counts, ranges, text box, 0-result state. Progressive
      enhancement of slice 1's `GET` form (Live Component or Turbo Frame — the plan decides); the URL
      stays the query, so a search is a link. Leaves a **slot** on the 0-result page for slice 13 (`search-alert-subscribe`).
      **Shipped** 2026-11-27 ([ADR-0028](./adr/0028-search-page-enhanced-by-re-requesting-itself-the-url-is-the-state.md)):
      neither — a lazy Stimulus controller re-requests `/browse` itself, swaps `<main>` and pushes the
      response's canonical URL; one route, one response, one limiter token per update. 400 ms debounce,
      text on submit only, 429 stays. 0-result state with recovery links and the empty alert slot.
      ADR-0026 AC-10 (the 10 req/s box re-run) met 2026-11-28 — PASS; merged as #41.
- [x] Seller contact channels *(before public launch — `listing-publish` plan Q4)* — **done 2026-12-01** (8 handles, 9 queue readiness, 10 relay) — the public listing
      page shows **no** seller data and no way to reach the seller. PRD §6: "explicitly preferred
      external channels" without exposing the email (Constitution §8). Each slice reverses
      `listing-publish`'s "the public read never selects `seller_id`" **for one named field only** —
      an ADR-0021 amendment, and `PublicListingTest`'s SQL assertion widened by exactly that field.
  - [x] 8. `seller-contact-handles` — phone and Telegram handle on the seller's profile (real content
        for the `/profile` placeholder, ADR-0015), opted in per channel, shown on their published
        listings. Validated as VOs (a Telegram handle is not free text).
        **Done 2026-11-28** ([ADR-0029](./adr/0029-seller-contact-handles-a-seller-profile-in-listing-derived-on-the-public-read.md)):
        `SellerProfile` in Listing keyed by `SellerId`; the public read `LEFT JOIN`s it on
        `p.seller_id = l.seller_id` (never selected), each handle gated by a `CASE` in SQL; nothing
        copied onto listings. 2574 tests; all AC-23 mutations bit.
  - [x] 9. `ops-queue-age-readiness` *(devops; before the first new Phase 2 mail)* — **done
        2026-11-29**: `jobs.messenger` (body only, never the status), a deploy check that the worker
        stays up, carry-over 4 closed by decision (ADR-0010 amendment). Owner, after deploy: the
        external keyword monitor and the stop-the-worker hand-check (infrastructure.md).
        Original scope: — teach
        `/health/ready` the age of the oldest `messenger_messages` row and the `failed` count, so a
        stopped worker stops looking healthy (infrastructure.md footgun #7, Phase 0 carry-over 2's
        remainder). Phase 2 triples the mail kinds; this is the cheapest moment to stop being blind.
        Also owns the decision on carry-over 4 (`messenger_messages` / `failed` growth).
  - [x] 10. `seller-contact-relay` — **done 2026-12-01** (ADR-0030): an `Enquiry` aggregate minted by
        `Listing::enquire()`, answered once on `/enquiries/{id}` (answer mail `Reply-To` = seller,
        enquiry mail none); the text is never stored; three id-keyed limiters (10/h, 20/day per
        sender, 20/day per listing); no links in a first message; "Report as spam" + the owner's
        `muzbar:listing:spam-reports`. 2823 tests; all AC-31 mutations bit. **Deferred:** member
        suspension (an Identity slice that may read the reports); inbound relay for more than one
        round (option C, its own ADR); a `listing_enquiry` retention window.
        Original scope: — a "message the seller" form that mails through the relay;
        neither side sees the other's address until the seller replies. Signed-in senders only
        (overlay trigger, ADR-0015 shape), rate-limited per sender and per listing (one more
        `cache.rate_limiter` limiter → `ClearsRateLimiters`), body is a free-text VO (`\p{Cc}` rule).
- [x] 30-day ad lifecycle (PRD §6):
  - [x] 11. `listing-expiry` — **done 2026-12-02** ([ADR-0031](./adr/0031-listing-expiry-a-predicate-on-a-stored-instant-renew-rechecks-like-publish.md)): a predicate, `expires_at >= :now` with the `Clock`'s instant bound, in three readers; renew re-checks like publish, never moves `published_at`; backfill = deploy + 30 d. — `expires_at` on publish (+30 days), **hidden from the public page and
        search the moment it passes**, renew from "Your listings" (+30 days). Plan question to answer
        first: is "expired" a **predicate** (`expires_at > now` in the public reads — no job can be
        late, the `required`-is-never-retroactive argument again) or an L-12 **state** that a job
        writes? Lean: predicate. **Backfill:** listings already published get `expires_at` = deploy
        time + 30 days, not `published_at` + 30 (which would hide them on deploy).
  - [x] 12. `listing-renewal-reminder` — **done 2026-12-03** ([ADR-0032](./adr/0032-renewal-reminders-on-scheduler-a-claim-then-mail-in-one-transaction.md)): Symfony Scheduler in the existing worker, hourly at :23 UTC; the mark is the `expires_at` warned about; a compare-and-set claim, never `save()`; claim then mail in one transaction; the link is "Your listings", no token. — the 3-day-prior warning mail with a renewal link: the
        slice's recurring work **re-opens ADR-0012 decision 5** (host cron vs Symfony Scheduler —
        Constitution §3's parenthetical scopes Scheduler to exactly this feature, and the worker-image
        gap that argued against it was fixed 2026-08-02). New ADR either way. **The renewal link's GET
        must not renew** — ADR-0011 (mail scanners prefetch links) and ADR-0015's accepted risk (no GET
        may change state for the signed-in user) — so "1-click" is a token link to a page with one
        button. Owner sign-off on that wording against PRD §6. Idempotent per listing per period.
- [ ] "Subscribe to this Search" (US-5, FR-6) — the `Notification` context:
  - [x] 13. `search-alert-subscribe` — **done 2026-12-03** ([ADR-0033](./adr/0033-search-alerts-a-notification-context-criteria-as-surviving-browse-parameters-dormant-not-pruned.md)): a `Notification` context with one `SearchAlert`; criteria = the browse URL's surviving parameters, refused (never dropped) when malformed, never rewritten; **Paused** = `droppedFrom(keptOf())` on read; subscribe from the 0-result slot, list and cancel on `/alerts`; 10/h per user. 3216 tests; all 26 AC-27 mutations bit. — `SearchAlert` aggregate: the facet params in Notification's
        own words + the subscriber's `UserId` (a signed-in, therefore verified, user — the PRD's
        overlay trigger), created from the 0-result slot; list and cancel own alerts. An alert
        whose attribute or option is later archived is a stale alert — decided (owner, 2026-12-03):
        kept **dormant**, like L-17, never pruned, and shown on "Your search alerts" as **Paused**
        with the dropped item's label — derived on read through Search's own resolution, never
        stored. The unsubscribe token moved to slice 14 (owner, 2026-12-03).
  - [x] 14. `search-alert-match` — **done 2026-12-04, passed `/verify` first time** ([ADR-0034](./adr/0034-search-alert-matching-enqueue-only-listener-one-fragment-one-notice-derived-unsubscribe.md)): `ListingPublished`'s first listener only enqueues `MatchSearchAlerts`; the worker matches each alert through Search's one fragment plus `AND l.id = :listing` (S-20, exact text only, no fifth copy of "live"); own listings (N-10) and dormant alerts (N-9) skipped first; one notice per member per listing (N-11), claimed with the mail in one transaction; a derived HMAC unsubscribe link with RFC 8058 one-click. Outbox declined again, on purpose. 3311 tests; all 23 AC-26 mutations bit.
- [x] 15. `phase2-gate` — **done 2026-12-06**: latency gate **MET** (p95 61–152 ms with 10 000 expired rows; B7 the watch item), deliverability gate **waived** by the owner (Gmail inbox, Yahoo Spam on a day-old domain; judged on real mail). Both gates below, as one proof slice like `phase1-gate`: re-run slice 4's
      benchmark on the final query — **seed some expired rows** (ADR-0031: expired listings stay
      `published` forever, and the seeder makes only live ones); send renewal and alert mail through the production relay to
      Gmail/Yahoo test inboxes (Outlook.com dropped by the owner 2026-12-06 — a known gap, phase2-gate AC-16) with SPF/DKIM/DMARC aligned, logged in docs/infrastructure.md.
- [x] `admin-styles` *(unnumbered; done 2026-12-21 — ADR-0006 amendment)* — Tailwind via
      `symfonycasts/tailwind-bundle`, `admin.css` on `admin/layout.html.twig`, theme read from
      `tokens.css` (ADR-0006 and its 2026-11-26 amendment). Not a gate item.
- [x] `admin-moderation` *(unnumbered; done 2026-12-21, `/verify` PASS first time — ADR-0042)* — admin pages for places
      (all / per kind) and listings: browse, inspect, **take down** (a `TakenDown` status the owner
      cannot publish out of), reinstate (→ `Withdrawn`, never public). Slice 1 of 3 of the admin work.
- [x] `admin-users` *(unnumbered; done 2026-12-22, `/verify` PASS in two iterations — ADR-0043)* — browse,
      search, inspect and create accounts (email only, no credential), verify an email and send a
      password link from the web; roles stay console-only. Slice 2 of 3 of the admin work.
- [x] `identity-erasure` *(unnumbered; done 2026-12-22, `/verify` PASS in two iterations — [spec](./specs/archive/identity-erasure/feature-spec.md))* —
      delete a user and everything they own (ADR-0044). Slice 3 of 3 of the admin work. Follow-up if wanted:
      self-service deletion on `/account`, same handler.
- **Gate — Search Latency Benchmark** — **MET 2026-12-06** (box, `adc2ee2`, 10 000 live + 10 000
      expired, B1–B8 load p95 61–152 ms; ADR-0026 2026-12-06 amendment) (PRD metric + validation #1): seed 10k+ mock listings; prove
      **p95 < 200 ms per scenario at 10 req/s arriving** (ADR-0026 as amended 2026-11-25), with the
      plans PostgreSQL *chooses* recorded as evidence — a seq scan is recorded with its reason, not
      "fixed" (ADR-0026 d.3; this replaces "every facet hits an index"). **Gate —
      Spam-Filter Clearance** (validation #3): renewal/alert emails clear major inbox filters via the
      external SMTP relay. **WAIVED by the owner 2026-12-06, not met:** Gmail inbox, a fresh Yahoo
      inbox Spam with every check passing (reputation of a day-old sending domain); judged on real
      mail instead (phase2-gate AC-22, docs/infrastructure.md §*real-mail monitoring*).
- [x] `admin-delete-listing` *(unnumbered; done 2026-12-25 — [spec](./specs/archive/admin-delete-listing/feature-spec.md))* —
      an admin deletes one listing for good, any status, title typed as confirmation. Not for sellers, not for places.
- [x] `catalog-brand-import` + `catalog-category-import` *(unnumbered; done 2026-12-25, PRs #69 and #70)* — the
      old muzbar's 119 categories and the brands of all five roots (445 for Instruments; 232, 62, 39 and 36
      for the others), from reviewed CSVs, plus an optional `model` text attribute on each root. On dev and
      production.
- [x] `gear-reference` *(unnumbered; deployed 2026-12-25: S1 and S2 in PR #72, S3 in PR #73 — [spec](./specs/gear-reference/feature-spec.md))* —
      one curated brand → model list in `Editorial`, in three slices: the list and its import; model
      suggestions while selling; articles and listings about the same gear shown to each other.

## Phase 3 — Directory, monetization & API sync *(PRD Phase 3)*

**Sliced 2026-12-07.** Phase 2's rule holds: **prod is consistent after each deploy on its own** —
no port without a consumer, no public state a later slice must repair, every new outside dependency
(tiles, Stripe) with its signal. Owner decisions taken at slicing:

- **Order: Directory → Billing → API.** Directory depends on nothing; Billing needs places to exist
  (the provider subscription); the API is the largest new write path and goes last. *(2026-12-20: Editorial, item 5b, inserted
  before Billing — it depends on nothing.)*
- **Listings get a location** — "ranks first in *local* search" is read literally. That adds a
  listing-location slice and a radius filter on `/browse`, both after the map slice, so the geo
  machinery (point VO, pin picker, distance query) is built once, in Directory, and reused.
- **No `ROLE_BUSINESS`.** Any verified user may add a place, buy a featured tier and mint an API
  key; **ownership is the permission** (your place, your listing, your key), with caps and limiters
  against abuse. ADR-0005 amendment in slice 1. `Role::Business` exists in the enum and `grant-role` accepts
  it, so deleting it is a data question: check no `identity_user` row holds it on the box first.

Cross-cutting leans, to be confirmed in each plan, not here: **no PostGIS** (the image stays
`postgres:16-alpine`; plain `double precision` lat/lng, a bounding-box prefilter on btree + haversine
— no expression index, the DBAL re-diff footgun); **no runtime geocoding API** (a pin, not an address
lookup); **Stripe Checkout + Customer Portal, hosted** (no card data, no cancel UI of our own; Stripe
sends the receipts, so Billing sends no mail); **featured is a predicate on a stored instant**
(`featured_until >= :now`, the `Clock`'s, bound — ADR-0031's shape: no job flips it off, so none
can be late). `MapPort` and `PaymentPort` (Constitution §3) are predictions: each slice creates one
only if something inside calls it.

**Directory** (US-3, FR-4):

- [x] 1. `directory-provider-profile` *(2026-12-07 — `ServiceProvider`, copied lifecycle with no publish
      gate, `GeoPoint` as two doubles, copied consent tick guarded by a `version`, cap 10, `/my-places` +
      `/places/{id}`; ADR-0036)* — the `Directory` context's first slice: a `ServiceProvider`
      aggregate (owner `UserId` local copy, name, kind — studio / rehearsal space / shop — description,
      address text, public contact handles, a **`GeoPoint`** VO with range checks), create/edit from an
      "Add Studio" overlay trigger (ADR-0015 shape), and a public page `/places/{id}` (one 404 for
      unknown/malformed/unpublished). Coordinates are plain number inputs here — JS-free first, the
      pin picker is slice 3's enhancement. Plan questions: published on save or a draft/publish step
      (lean: L-12's lifecycle, `Draft → Published ⇄ Withdrawn`); one place per user or many (lean:
      many, capped); public contact data is a **business's**, not a private seller's — so no relay,
      but still opt-in per field. `directory_service_provider` on the erasure list.
- [x] 2. `directory-rooms-equipment` *(2026-12-09 — rooms as parts of `ServiceProvider`, an inner
      entity with a local `RoomId`, `jsonb` so the `version` guards them, ≤ 20 per place, free-text
      equipment, Directory's own `Price`/`Currency`; ADR-0037)* — rooms with specs (name, size m², capacity, hourly price as
      `Price`) and an equipment list, shown on the place page. Plan question: parts of
      `ServiceProvider` (ADR-0017's test: nothing points at a room, a place has a handful — lean:
      parts, the `AttributeValues` shape) and whether equipment is free text or reuses Catalog's
      schema (lean: free text per room — a studio's mic list is not a listing, and a Catalog
      crossing for it is a big ADR for little search value; revisit if equipment ever becomes a
      facet).
- [x] 3. `directory-map` *(2026-12-10 — `/places`: a paged list that becomes a Leaflet map, one
      statement, `BoundingBox` clamps, OSM raster tiles through an nginx cache that forwards no client
      header, no `MapPort`; ADR-0038)* — the public map: Leaflet via importmap (CSS too; own Dockerfile `ls` +
      `deploy.yml` fetch, ADR-0027's rule), pins for published places in the viewport (a bounding-box
      read, Directory's own adapter), **swipeable cards that centre the map on the selected pin**
      (PRD UX §), kind filter, and a **JS-free fallback list** (paged, newest first) on the same URL —
      ADR-0028's "the page is the component" if it fits. The **pin picker** on the place form moved
      to 3b (2026-12-10). **New ADR: the tile source** — OSM's public tiles (usage policy, attribution, every
      visitor's IP sent to a third party: re-read ADR-0003's no-consent-banner amendment), a keyed
      provider's free tier, or **self-hosted PMTiles** served by nginx (no third party at all;
      a region extract sized against the box). Rate-limit the bbox read like `/browse`.

- [x] 3b. `directory-pin-picker` — a pin picker on the place form (`/my-places` create and edit):
      click or drag a pin on a Leaflet map to fill the two coordinate inputs, which stay the JS-free
      path. Reuses slice 3's Leaflet package and `/tiles` cache (ADR-0038); its own lazy controller
      with its own Dockerfile `ls` + `deploy.yml` fetch (ADR-0027). Split out of slice 3 at its
      plan (2026-12-10, Q1); lands before `listing-location`, which needs the picker on two forms.

**Listing location** (needed by the gate's "local search"):

- [x] 4. `listing-location` *(2026-12-12 — the pin snapped to a 0.05° grid in the Domain, optional,
      two nullable doubles + a CHECK, an OSM link on the public page, the picker inside the Live
      Component; ADR-0039)* — a listing's location: Listing's own `GeoPoint` (a local copy —
      never Directory's VO, ADR-0019 d.1), set on `/sell` and edit with slice 3b's pin picker, shown on
      the public page. **Privacy is the plan's first question:** a private seller's pin is often their
      home, so the stored or shown point must be **coarse** (rounded to a grid, or a chosen town from
      a bundled gazetteer such as GeoNames `cities15000` — which also gives a name to display without
      reverse geocoding). Existing listings have no location: nullable, and **not retroactive**
      (L-13's argument) — required at publish going forward, or never required (owner). The API
      (slice 10) must be able to set it.
- [x] 5. `search-near` *(implemented 2026-12-12 — a centre snapped to the 0.05° grid from two
      inputs or "Use my location", radii 10/25/50/100/250 km, haversine in the one fragment, `near`
      in `AlertCriteria`, B10 seeded; ADR-0040. **Box B10 run PASS 2026-12-12** (B10 load p95 80 ms; docs/infrastructure.md results log).)*
      — "near X within N km" on `/browse`: a centre (a gazetteer town or the
      browser's position, never stored) + radius, **in `PostgresSearch`'s one fragment** (ADR-0023
      watch item), listings without a location excluded only while the filter is on; an alert
      criterion too (`AlertCriteria` and `BrowseParameters` move together — ADR-0033's footgun: a
      shape change is a change to stored alerts). **Re-run the benchmark with a radius scenario**
      (B9+); B7 is already the watch item.

**Editorial** *(added 2026-12-20 by the owner — not in the PRD; depends on nothing, placed before
Billing so content has time to be indexed before launch)*:

- [x] 5b. `editorial-articles` *(implemented 2026-12-20 — `Editorial` context, one `Article` with a
      kind, lifecycle copied with `published_at` frozen at first publish, slugs unique per kind and
      frozen, Markdown rendered in Infrastructure through `article_markdown`; ADR-0041.)* — the **`Editorial`** context's first slice (a new context:
      Constitution §4 amendment + a new ADR). One `Article` aggregate with a **`kind`** enum —
      `News | General | Brand | Model` — and one structure: **title** (≤ 150), **lede** (≤ 300),
      **text** (Markdown, non-empty, no cap), **slug**, `published_at`. Decisions taken at the
      2026-12-20 grilling (Q1–Q30):
      - **Admin only** (`ROLE_ADMIN`, `/admin/articles`): a table filterable by kind and status, one
        JS-free form (kind, title, slug, lede, text), the rendered Markdown **preview under the form**
        on the edit page through the public template's partial. Every field required at birth, so a
        draft is always complete. No author column (no byline, nothing to erase). English only.
      - **Lifecycle `Draft → Published ⇄ Unpublished`** — `Listing`'s, **copied, not shared**; publish
        has no gate. `published_at` is set on the **first** publish and never moves (no backdating, no
        scheduling). Edits to a published article go live at once; last write wins, no `version`
        (one admin). Only **drafts** may be hard-deleted; a published article can only be unpublished.
        No domain event (no consumer — add it with its first listener).
      - **Kind is fixed at creation.** Brand/Model articles are **free-standing** — no reference to a
        Catalog option (Model options do not exist yet, ADR-0017 D14); superseded by `gear-reference` (ADR-0045).
      - **URLs per kind:** `/news/{slug}`, `/articles/{slug}`, `/brands/{slug}`, `/models/{slug}`, each
        with an index at the bare path. Slug from the title via the existing `AsciiSlugger('en', [])`,
        editable until first publish, then **frozen** (no redirect table); `^[a-z0-9]+(-[a-z0-9]+)*$`,
        ≤ 100; `UNIQUE (kind, slug)`. A taken slug is **refused** as a form error, never suffixed
        (pre-check + index backstop; a unique violation closes the EM — re-render through DBAL).
      - **Public pages are indexable** (unlike `/browse`): lede → `<meta name="description">`,
        `og:title`/`og:description`, `<link rel="canonical">`; Umami on (base layout). Draft,
        unpublished, unknown and malformed are **one 404, for everyone** — admins preview on the edit
        page. Article page **1 statement**; index **1 statement** (`COUNT(*) OVER ()`, like `/places`),
        20 per page — News/General newest first with the date, Brands/Models A–Z without it. An empty
        index is a 200 "Nothing here yet". No rate limiter, no HTTP cache.
      - **Markdown:** `league/commonmark` (new dependency), `html_input: strip`,
        `allow_unsafe_links: false`, images disabled, no extensions; external links `rel="noopener"`,
        no `nofollow`. **No images at all in v1** (no file storage exists — its own slice).
      - **Nav:** one "News" link in the public layout; the other sections are reachable by URL and get
        nav links once they have content. `/` stays the coming-soon stub.
      - **Out:** articles are not in `/browse`, full-text search or alerts; no sitemap.xml or RSS
        (`ponytail:` sitemap when the index pages stop being enough for crawlers).

**Images** *(added 2026-12-25 by the owner — not in the PRD; placed before Billing)*:

Shared decisions, to be recorded in a new ADR (with a Constitution amendment) by 5c. Files live in a
`media` volume on the box, written by the app and served read-only by nginx under `/media/`; object
storage can replace it behind the same port. Uploads are processed in the request with GD: JPEG, PNG or
WebP, ≤ 10 MB and ≤ 25 megapixels, dimensions checked before decoding. Output is two WebP files (large
1600 px, thumbnail 400 px), rotation fixed, EXIF/GPS dropped, **the original not kept**. Each aggregate
holds its own image data and each context states its own port; one engine in `Infrastructure/Media`
serves them all, through one adapter per context. Deleting an image, its owner or the account deletes the files, and a daily job removes files
nothing refers to after 7 days. (Exception: pictures inside an article's text, 5i, are never deleted automatically.) Photos of a withdrawn listing or place stay reachable by their
unguessable URL; admin removal deletes the file. **Out:** room photos, cropping, images in emails,
photos from the old site.

- [x] 5c. `article-header-image` — the shared base above, plus one optional header image with alt text,
      shown in the article lists, the article's header and `og:image`. First because only admins upload,
      so storage and deploy are proven with trusted files. Adds `gd` and `exif`, raises PHP's 2 MB file /
      8 MB request limits, reports disk use in `/health/ready`, and adds a media backup and restore step
      to the runbook (`make db.dump` does not cover files).
- [x] 5d. `listing-photos` — up to **5** per listing, the first is the cover: add one at a time, remove,
      "make cover". Upload is on the edit page, separate from the main form (the Live Component still
      writes nothing). Gallery with thumbnails on the public page, cover on "Your listings". A photo is
      **not required to publish**; an "Add photos" prompt follows publishing. Writes lock the listing
      row, so parallel uploads can neither pass 5 nor lose a photo. A per-user upload limit; an admin can
      remove a photo.
- [x] 5e. `search-thumbnails` — **built together with 5d** (owner, 2026-12-26). Covers on `/browse` cards, a placeholder when there is none. Its own
      slice because it changes the search query: **re-run the benchmark on the box** (before the deploy).
- [x] 5f. `place-photos` — up to **10** per shop, studio or rehearsal space, reusing 5d's gallery and
      controls; cover in the `/places` list. The place's `version` guards parallel uploads. Admin removal.
- [x] 5g. `multi-file-upload` *(implemented 2026-12-26 — no PHP change and no JSON reply: the script reads the edit page each upload
      already redirects to)* — choose several photos at once, for listings and places. A Stimulus
      controller sends them **one request per file, in turn**, so the request limits stay as they are;
      progress and an error per file, and files past the cap are refused by name. Without JavaScript,
      one at a time still works.
- [ ] 5h. `photo-drag-ordering` — drag photos into order, for listings and places; the first is the cover.
      One reorder operation on each aggregate, refused if the ids sent are not exactly the ones held (a
      stale page). "Move earlier/later" buttons do the same for keyboard and no-JavaScript users.
- [x] 5i. `article-body-images` *(implemented 2026-12-27, before 5h — body pictures are never deleted automatically)* — an upload button in the article editor inserts `![alt](/media/…)` at the
      cursor. Only our own article images render; external ones stay as alt text.

**Billing** (US-4, FR-5):

- [ ] 6. `billing-listing-boost` — the `Billing` context's first slice and the first money: "Feature
      this listing for 7 days" on "Your listings" → **Stripe Checkout** (one-off) → webhook
      `checkout.session.completed` → Billing records a `Boost` (`featured_until`) → a "Featured" badge
      on the public page. **New ADR: Stripe** — hosted Checkout, signature verification on the raw
      body, **idempotency by Stripe event id** (a unique row, `ON CONFLICT DO NOTHING`), out-of-order
      and replayed events, test vs live keys (`STRIPE_*` in the box `.env`; `deploy.yml` checks the
      webhook secret is set), refunds/disputes (lean: a refund ends the boost), and **who owns
      "featured"** (Billing stores the instant; Listing and Search read it — Search may read any
      table, ADR-0023; Listing's page through a port in its own words). EU VAT / Stripe Tax is an
      owner question **before live mode**, not before test mode. A boost stacks from
      `max(now, featured_until)`. Expiry interplay: boosting an expired listing is refused (L-30).
- [ ] 7. `search-featured-first` — featured listings rank first on `/browse` (and within
      `search-near`), then newest; the order key reads the boost instant **bound `:now`**. The
      ordering is a Search policy with a predicate in it, so S-rule + mutation. **Benchmark re-run**:
      a new `ORDER BY` can change every plan the gate recorded. Featured is never a filter that hides
      unfeatured results, and alert matching (S-20) ignores it.
- [ ] 8. `billing-provider-subscription` — the monthly "premium badge" for a place: Checkout in
      subscription mode, webhooks `customer.subscription.created|updated|deleted` (+ `invoice.paid`
      if the plan needs it), featured while the subscription's current period has not ended (the same
      predicate shape as slice 6 — two producers of one instant, or one per product: plan question);
      the badge and **first on the map's list**; cancel and card changes through **Stripe's Customer
      Portal** (one link, no UI of ours). A Stripe `Customer` per user, created lazily.

**Commercial API** (FR-2):

- [ ] 9. `identity-api-keys` — an `ApiKey` aggregate in Identity (Constitution §4): minted on
      `/account/api-keys`, **shown once**, stored hashed (a fast hash — the key is high-entropy, a
      password hash would make every request slow), a visible prefix for lookup, revocable,
      `last_used_at`, capped per user. An authenticator on `/api/*` (stateless firewall, no session,
      no CSRF, never the login overlay — a 401 JSON body). **Consumer, so the port is not
      scaffolding:** `GET /api/listings` — the key holder's own listings, read-only. **New ADR:** plain
      Symfony controllers + a JSON shape of our own vs API Platform (ADR-0001 says consider it; lean:
      plain — API Platform's state providers want to sit where the handlers already are). A limiter
      keyed by **key id**, never IP.
- [ ] 10. `api-listing-sync` — writes: create/update a draft **by the shop's own `external_ref`**
      (unique per seller — an upsert, so a re-run sync is idempotent), publish, withdraw, renew;
      attribute values by **code and option label**, resolved against `schemaOf()` under
      `holdSteady()` through **the same handlers** the pages use (an API write is not a second rule
      set). Plus the read the shop needs to map its inventory: `GET /api/categories` and a category's
      effective schema. Plan questions: does a sync of an unchanged published listing renew it (lean:
      no — renew is explicit, ADR-0031); per-request batch size; an error body that names the field.
      `ListingPublished` from an API publish reaches alert matching unchanged — test it.

- [ ] 11. `phase3-gate` — a proof slice, like `phase1-gate`/`phase2-gate`:
- **Gate — Monetization loop end-to-end:** a business user purchases a featured tier via Stripe test
      mode, the webhook flips the flag, and the featured listing ranks first in local search. Alpha
      telemetry begins feeding the MRR-vs-cost and completion-rate baselines (PRD weak-spot #1).
      *Slicing notes:* "local search" = `search-near` (5) with `search-featured-first` (7), on the box,
      Stripe **test mode**, the real webhook through Traefik (not the Stripe CLI forwarder). MRR is
      read from Stripe, not recomputed by us — a console report or the Stripe dashboard, owner's
      call in the plan; "cost" is the box's line in docs/infrastructure.md. Completion rate needs a
      definition first (lean: `/sell` opened → published within the session, from Umami events).

---

## Waiting for the user UI

Specified, but not started until work on the user-facing (seller) UI begins, because the form is most of
the work.

- [ ] `listing-unlisted-brand` — "My brand isn't listed" in the seller form; the admin approves the typed
      name, maps it to an existing brand, or ignores it. Behaviour agreed 2026-12-23
      ([spec](./specs/listing-unlisted-brand/feature-spec.md)); no technical plan yet. The Brand
      import it needs is done.

---

## Last — deferred operational activations

Work that is **built, tested and merged, but deliberately not switched on**. Each item is here because
turning it on early buys nothing and costs attention; each is also a written promise the system is not
yet keeping, which is the reason they get their own section instead of a line in a runbook.

- [ ] **Enable the `identity-challenge-pruning` cron.** *Deferred 2026-08-02, by decision — to the very
      end, once everything else is done.* The `muzbar:identity:prune-challenges` command shipped with
      slice 4 (merged to `main` in #13) and is fully tested, but **nothing invokes it on the box**: the
      crontab line in [docs/infrastructure.md](./infrastructure.md) is documented and not installed.
      Deferring is reasonable — the retention windows are 7 and 30 days, the tables gain a few rows per
      registration, and there is no production traffic yet, so the backlog cannot become interesting on
      the timescale of the remaining phases.
      **What it means in the meantime, stated plainly so nobody has to infer it:** ADR-0012 records a
      retention policy that **is not in force**. `jobs.challenge_pruning.stale` in `/health/ready` will
      read `true` permanently and `last_run` will be absent — so the one signal built to mean *"the
      pruner stopped"* currently means *"the pruner never started"*, and anyone reading that endpoint
      before this item is ticked will be reading a false alarm. That is the price of the deferral and
      it is worth paying; it is not worth forgetting.
      When it is enabled, follow the first-run procedure rather than just adding the line: the first
      real run is the only one that can meet an unbounded backlog, so rehearse with `--dry-run`, then
      an explicit small `--limit`, then let cron take it.

## Cross-cutting, every phase

Security (email isolation, input validation, authz on mutations), accessibility/responsive UI, and
**FORboehpyk.md** kept current with the bugs hit and lessons learned. GDPR review before public
launch, including a **privacy-policy page that names Umami** (ADR-0003 amendment 2026-11-26). Revisit Meilisearch **only** if the Phase 2 benchmark fails on real data.

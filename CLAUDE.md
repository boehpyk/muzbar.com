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

**Status (2026-12-25):** Phases 0, 1 and 2 are complete. Phase 3 is in progress: Directory, listing location,
`search-near`, Editorial, the admin slices and `gear-reference` are built; **Images are in progress (5f–5i left)**, then Billing
([roadmap](./docs/roadmap.md)). Still open from Phase 0: the Claude Code hooks from
[docs/tooling.md](./docs/tooling.md). What each slice shipped, and why: [docs/history.md](./docs/history.md).

## Where the detailed rules live

This file holds only what applies everywhere. The footguns and invariants of each area are in
`.claude/rules/*.md`, and Claude Code loads each one **when it reads a file matching that rule's `paths:`**.

- **Before planning, or creating files in an area you have not read yet, open its rule file yourself** —
  nothing has triggered it. The same goes for a shell-only task (deploy, benchmark, erasure).
- A comment, ADR or spec that says "CLAUDE.md" about a footgun may mean one of these files.

| Rule file | Covers |
|---|---|
| [benchmark](./.claude/rules/benchmark.md) | The search benchmark |
| [catalog](./.claude/rules/catalog.md) | Catalog: tree, attributes, C-rules |
| [cross-context](./.claude/rules/cross-context.md) | Catalog ↔ Listing ↔ Search: ports, locks, archive and dormant values, money |
| [directory-map](./.claude/rules/directory-map.md) | The places map, tile cache and pin picker |
| [directory](./.claude/rules/directory.md) | Directory: places and rooms |
| [domain](./.claude/rules/domain.md) | Domain and Application code, value objects, ports |
| [editorial](./.claude/rules/editorial.md) | Editorial: articles and the gear list |
| [erasure](./.claude/rules/erasure.md) | GDPR erasure |
| [frontend](./.claude/rules/frontend.md) | Styles, AssetMapper, Stimulus |
| [http](./.claude/rules/http.md) | Routes, redirects, the intended action and the login overlay |
| [identity](./.claude/rules/identity.md) | Identity: sign-in, Google, reset, pruning, account administration |
| [infrastructure](./.claude/rules/infrastructure.md) | Docker, env, nginx, logging, mail queue, Sentry, deploy |
| [listing-form](./.claude/rules/listing-form.md) | The seller form and its Live Component |
| [listing](./.claude/rules/listing.md) | Listing: values, publish, contact, relay, expiry, reminders, location |
| [media](./.claude/rules/media.md) | Uploaded pictures: storage, processing, sweep, backup |
| [moderation](./.claude/rules/moderation.md) | Admin moderation of listings and places |
| [notification](./.claude/rules/notification.md) | Notification: search alerts and their mail |
| [persistence](./.claude/rules/persistence.md) | Doctrine, DBAL and read models |
| [search](./.claude/rules/search.md) | Search and /browse |
| [testing](./.claude/rules/testing.md) | Tests |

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
# Uploaded pictures — the sweep runs daily at 03:41 UTC in messenger-worker (ADR-0046); back up the database first, then media
make console cmd="muzbar:media:sweep --dry-run"                  # report only
make media.dump                                                  # archive to backups/, straight after `make db.dump`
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

## Conventions

- **PHP:** constructor property promotion; explicit return types; typed params everywhere; enums with
  TitleCase cases (one deliberate exception: `Currency`'s cases are ISO 4217 codes, `EUR` not `Eur`); curly braces on all control structures; no dead code; no secrets in source.
- **Domain purity:** zero `use Symfony\...` / `use Doctrine\...` in `Domain/`. Doctrine mapping is an
  infrastructure concern. Model the business, not the table.
- **Config:** never read env vars outside `config/` / DI parameters; inject configured values.
- **Validation:** untrusted input is validated at the Infrastructure boundary before reaching the
  Domain. The search-query sanitizer is security-critical.
- **Tests** ([rules](./.claude/rules/testing.md)): Domain gets pure unit tests; Application/Infrastructure get
  integration tests against `muzbar_test`, **never** the dev DB. A test encodes what the code *should* do, never what
  it was observed doing. **Never put work inside `assert()`** (CI skips it). DAMA rolls back Postgres, not Redis.
  **Never run two suites at once** — they share one Redis.

## Rules that cross contexts

Each is explained in full in the rule file named; they are repeated here because the code that breaks one is
usually written somewhere that file does not load.

- **Every new public reader of listings adds the live predicate** — `status = 'published'` and
  `expires_at >= :now`, with `:now` from `Clock`, never SQL `now()` (`listing`).
- **A public read never selects `seller_id`/`owner_id`**, names its columns, and filters status in SQL (`listing`, `directory`).
- **Every write that files a listing runs inside `holdSteady()`, and events are dispatched after it returns.
  Every Catalog write runs under `CategoryTreeLock`** (`cross-context`, `catalog`).
- **A background write of a `Listing` is a compare-and-set, never `save()`** (`listing`, `moderation`).
- **A renamed column in a `listing_*` or `catalog_*` table must be grepped in `Infrastructure/Search/`** — it breaks
  at runtime, not at compile time; `title`/`description` also feed a database trigger (`search`).
- **A new table, or a queued message that names a person, must be classified for erasure** (`erasure`).
- **Never use `InputBag`'s typed getters on public query strings** — `?f=x` becomes a 400 (`search`).
- **A free-text value object refuses control characters and invalid UTF-8**, not just excess length (`domain`).
- **Anything logged at `error` or above leaves the box** (Sentry): never log an address, token or secret (`infrastructure`).
- **No GET route may change state on behalf of the signed-in user** (ADR-0015). Redirects to a stored target go
  through `HttpUtils` (`http`).
- **A new Stimulus controller or importmap package adds its own Dockerfile `ls` and `deploy.yml` fetch** (`frontend`).
- **A bare `%env(FOO)%` makes `FOO` a boot-time dependency of every kernel**, worker and CI included (`infrastructure`).

## SDLC

Lean solo Spec-Driven Development. Loop: **`/plan` → `/implement` → `/verify`.** Every feature gets a
short spec in `docs/specs/<feature>/`. Details: [docs/sdlc.md](./docs/sdlc.md). Agents/commands:
[docs/tooling.md](./docs/tooling.md).

**Branching:** GitHub Flow — `feature/<name>` (or `fix/<name>`) → PR → squash-merge to protected
`main` → build image → **manual-gated** deploy. Never `git pull` on prod. See [docs/cicd.md](./docs/cicd.md).

- **The commit-msg hook rejects subjects over 72 characters** — it fails after the pre-commit stage
  passed, so check `git log` that the commit landed.

## Documentation duties

When behaviour changes, update:

- **the matching `.claude/rules/<area>.md`** — a new footgun, invariant or convention of one area. A new context gets
  a new file with `paths:` and a row in the table above;
- **this file** — only if the rule applies everywhere or a command changed. Keep it under 30k characters;
- **[docs/history.md](./docs/history.md)** — a finished slice's story, appended at the end. Never here;
- the relevant ADR, if a decision changed;
- [FORboehpyk.md](./FORboehpyk.md) — the running plain-language project story: capture bugs hit and lessons, per the
  owner's standing rule.

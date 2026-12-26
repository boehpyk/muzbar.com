# ADR-0036: Directory context — `ServiceProvider` with a copied lifecycle, `GeoPoint` as two doubles, a copied contact tick guarded by a version

- **Status:** Accepted
- **Date:** 2026-12-07
- **Established by** the `directory-provider-profile` slice ([spec](../specs/directory-provider-profile/feature-spec.md)
  Q1–Q9; [plan](../specs/directory-provider-profile/technical-plan.md) D1–D12; owner approved
  2026-12-07, answering Q2/Q3/Q5/Q6/Q8) — Phase 3 item 1.
- **Amends** ADR-0005, ADR-0009, ADR-0015 and ADR-0029 — see the dated 2026-12-07 amendments at the
  foot of each. **ADR-0007 is applied, not amended:** `GeoPoint` is its 2026-11-17 amendment's rule
  (a multi-part value object is an `<embeddable>`), used a second time after `Price`.
  **Constitution: no change** — §4 already names `Directory` and `ServiceProvider`; §3's `MapPort`
  waits for an inside caller, and there is none here.

## Context

PRD US-3: *"create a business profile with coordinates … so that local musicians can find my
physical location"*; §6: an "Add Studio" action behind the login overlay. Constitution §4 gives
`Directory` the service providers (studios, rehearsal spaces, shops) and geo. Nothing exists in the
context yet. Forces:

- **Nothing in the use case needs a fact another context owns.** The owner is the signed-in member;
  there is no category, no listing, no mail.
- **`Listing` already has the lifecycle the owner wants** (`Draft → Published ⇄ Withdrawn`, L-12),
  but its `publish()` carries a completeness gate (L-2/L-9/L-13) because its schema can change under
  it. A place's required fields are fixed.
- **`Listing` already has the contact channels** (`PhoneNumber`, `TelegramHandle`, ADR-0029) and a
  per-channel consent tick whose display is decided in SQL. ADR-0019 d.2 forbids importing another
  context's value objects.
- **Item 3 (map) and item 5 (radius search) will read the point** as a bounding box and a distance.
  The box runs `postgres:16-alpine` with no spatial extension.
- **One person runs it**: no lock, port or column the slice cannot justify.

## Decision

1. **`Directory` is its own context with one aggregate, `ServiceProvider`, and no cross-context port
   (D1).** Its Domain and Application import only `Directory\` and `App\Domain\Shared`; the owner's id
   arrives from the session as `OwnerId`, Directory's local name for an account id.
   `DirectoryIsolationTest` (copied from `NotificationIsolationTest`) proves it. A later context that
   needs Directory (Billing, item 8) states its need as its **own** port, adapter in
   `Infrastructure/Directory/Integration` (ADR-0019 d.4).
2. **Code says *service provider*, the UI says *place* (D2).** PHP identifiers, tables and exceptions:
   `ServiceProvider`, `directory_service_provider`. Routes, templates and copy: `/places/{id}`,
   `/my-places`, "Your places". Never "studio" in code — a studio is one `ProviderKind`.
3. **The lifecycle is `Listing`'s shape, copied, not shared; publish has no gate (D3, D-9).**
   `Draft → Published` and `Withdrawn → Published` by `publish()` (a no-op when published),
   `Published → Withdrawn` by `withdraw()` (refused on a draft, a no-op when withdrawn); nothing
   returns to `Draft`; `publishedAt` null iff never published, moved forward on publish-again. Its own
   `ProviderStatus` enum. **No base class, no shared enum, no trait.** `publish()` checks only
   ownership (D-2): every required field is required **at birth** and on every revise, so there is
   nothing left to check. The aggregate's docblock says so, so nobody "aligns" it with `Listing`.
4. **Many places per owner, at most `MAX_PLACES = 10`, every status counted, decided on a count with
   no lock (D4, D-11).** `register()` is handed `countOwnedBy()` and refuses at `>= 10`. Two
   concurrent creates at 9 can make 11 — only a member racing themselves — accepted with a
   `ponytail:` naming the upgrade (`pg_advisory_xact_lock(hashtext(owner_id))` around count + insert);
   N-5's precedent. The number is the free allowance; raising it per owner is a Billing slice's change.
5. **`GeoPoint` is a value object over two `double precision` columns, mapped as an embeddable; no
   PostGIS (D5, D-6).** Decimal notation only (`^-?[0-9]{1,3}(\.[0-9]+)?$`, `/D`, no `/u`, ≤ 32 bytes
   after `trim(' ')`), latitude `[-90, 90]` and longitude `[-180, 180]` inclusive, latitude checked
   first, rounded to 6 decimals and `+ 0.0` so `-0` is never stored. **Never nullable**: Doctrine
   hydrates a null embeddable as an object of nulls, a `TypeError` on a readonly VO.
6. **The contact VOs and the consent tick are copied into Directory (D6, D-8).** `PhoneNumber` and
   `TelegramHandle` are copied file-for-file with Directory's own exceptions and DBAL types; each
   docblock names its twin and says *copied, not shared*. No mirror test: unlike `Currency`, these
   are rules with two owners that may diverge (a business may one day want an extension). Each of
   phone, Telegram and website has a `*_shown` tick, off by default; **shown ⇒ a handle**, decided by
   the aggregate for every channel **before any assignment** (L-18's twin). Display is decided **in
   SQL** — `CASE WHEN phone_shown THEN phone END` per channel in the one public read — never by a PHP
   `if` on a raw handle; un-ticking hides on the next view and keeps the handle (L-19's twin).
   `SellerProfile`'s docblock points here, so the twin is visible from both sides.
7. **`WebsiteUrl` is a closed ASCII whitelist, http(s) only (D7).** `trim(' ')`; `https://` prepended
   when no scheme is present; then scheme `https?`, a host of at least two LDH labels (the last
   alphabetic or `xn--…`), an optional port, an optional path/query/fragment of RFC 3986 characters;
   `/D`, no `/u`, ≤ 200 bytes after the prefix. Every other scheme, whitespace, quotes, `<>`, `\`,
   control bytes and non-ASCII are refused — IDN hosts must be punycode (the named ceiling).
   Rendered `rel="nofollow ugc noopener"`, Twig-escaped, never `|raw`.
8. **No rate limiter (D8).** Creating needs a verified account and D-11 bounds it; edits harm nobody.
   A `ponytail:` in the controller names the limiter to add if abuse ever shows.
9. **No domain event (D9).** Nothing consumes one: the map reads the table; Billing will read through
   a port at request time. `ServiceProvider` does not use `RecordsEvents`.
10. **Writes are flushes guarded by an optimistic `version` — no lock, no full-row `UPDATE` (D10,
    D-13).** Every write touches one aggregate and reads no foreign fact, so no `holdSteady()` and no
    tree lock. But D-8 spans two columns per channel, so `SellerProfile`'s two-tab bug applies: a
    flush names only changed columns, and two saves loaded before either commits can merge into
    `phone_shown = true, phone = NULL`. Doctrine's optimistic lock (`version integer NOT NULL`,
    `version="true"`) makes the second such save fail with `OptimisticLockException` → **409**,
    nothing written, re-rendered from the submitted data (the exception closes the EM).
    `ServiceProvider` holds `private int $version = 1;` with no reader and no rule — a concurrency
    token Doctrine owns, documented as such; no import, so Domain purity holds. **D-13:** *a save
    never lands on a load that another save has overtaken.*
11. **One 404 for everything not public; the public read never selects `owner_id` (D11, D-10, D-12).**
    `findPublished()` names its columns, filters `status = 'published'` in SQL and answers a malformed
    id with no statement; draft, withdrawn, unknown and malformed are one 404 for everyone, the owner
    included (no preview). Owner routes answer someone else's place with the same 404, never
    `AccessDenied` (which would run the entry point and overwrite the stashed target path). No route
    `requirements`.
12. **Owner pages live under `/my-places` (D12).** `^/places/` stays public; `/places/new` beside
    `/places/{id}` would make "new" a route-ordering question. `access_control:
    { path: ^/my-places(/|$), roles: ROLE_USER }` (anchored) **and** `#[IsGranted('ROLE_USER')]`. No
    `ROLE_BUSINESS`: any verified member may own places; ownership (D-2) is the permission.

## Alternatives

- **A shared `Publishable` base, trait or status enum with `Listing`.** It would carry L-13's gate or
  hide its absence; the two lifecycles share a shape, not a reason. Rejected (CLAUDE.md's rule on
  structurally identical aggregates).
- **Import Listing's `PhoneNumber`/`TelegramHandle`.** Breaks ADR-0019 d.2. **A shared
  `PhoneNumberShape` trait** (`UuidIdShape`'s precedent) fits an identity convention, not a business
  rule two owners may change apart. Rejected.
- **Filled = shown** (no tick; the planner's first recommendation). A business could not hold a
  number privately. The owner chose the tick (Q3).
- **PostGIS `geography(Point)`.** Real spatial index and `ST_DWithin`, at the cost of swapping the
  Postgres image (a Constitution-row change), a custom DBAL type Doctrine re-diffs and an extension in
  every test database — for a few thousand rows a btree serves. The upgrade stays open: a later
  migration can derive a `geography` column from the two doubles.
- **Integer microdegrees** (`Price`'s minor-units idea): exactness buys nothing for a pin (6 dp ≈
  0.1 m) and every trig read divides back. **`numeric(9,6)`**: strings through PDO, slower trig,
  nothing gained once the VO rounds. Rejected.
- **A nullable point.** A null embeddable hydrates as an object of nulls, and a place without a point
  would need a publish gate. Both coordinates are required at birth (Q9).
- **Full-row `UPDATE`** (`SellerProfile`'s fix, ADR-0029 amendment). This row also holds `status` and
  `published_at`: a revise loaded before a concurrent withdraw would write `status = 'published'`
  back — silently republishing. **`SELECT … FOR UPDATE`** on load needs a transaction spanning load to
  flush — a new transactional port and DBAL `transactional()` + `clear()` to survive domain refusals.
  Rejected for a two-tab race.
- **A version in the form** (stale-tab protection across minutes). Not done: the second form wins
  wholesale, which keeps every invariant; a `ponytail:` names it.
- **A `ServiceProviderPublished` event.** No listener — scaffolding. Rejected (D9).
- **A per-owner unique constraint or a lock for the cap.** No index can express a count; a lock for a
  member racing themselves is not worth its code.
- **`ROLE_BUSINESS`.** A role that grants what ownership already grants. Not used in Phase 3; the
  enum case stays (Q8: deleting it is a data question).

## Consequences

- **Easy:** Directory stands alone — a schema or rule change in another context cannot break it.
  Item 3's bounding box is `latitude BETWEEN … AND longitude BETWEEN …` on a plain btree; item 5's
  radius is a bbox prefilter plus haversine. A new channel is a VO, a column pair, a `CASE` and one
  line in D-8.
- **Hard / to watch:**
  - Two copies of the phone and Telegram rules, and of the tick rule. A fix in one context is **not**
    a fix in the other — on purpose; each docblock names its twin.
  - The `version` column is the only thing that keeps D-8 whole under two tabs. Never drop it to
    "simplify"; never replace the flush with a full-row `UPDATE` (republishes).
  - **Every write path must answer `OptimisticLockException`**, not only the edit this decision was
    written for: the version makes every flush refusable. `/verify` found withdraw uncaught — a
    concurrent double-click was a 500 and a Sentry event; it is now a 303 with a flash (2026-12-07).
  - The cap can overshoot by one under a self-race (`ponytail:`).
  - Coordinates are typed by hand: a swapped pair inside both ranges cannot be caught (item 3's pin
    picker is the fix; the public page's OpenStreetMap link lets the owner check). Null Island
    (`0, 0`) is accepted.
  - Anyone can register any business name: the public page says the details are unverified;
    moderation is an admin slice.
  - `directory_service_provider` is on the erasure list (ADR-0009 amendment); no FK, orphans possible.
  - Deploy: migrate before or with the code — both route groups 500 without the table.

## Amendment, 2026-12-09 — D-13 covers rooms; D-14…D-18; three more write paths

[ADR-0037](./0037-rooms-parts-of-service-provider-inner-entity-jsonb-guarded-by-version.md)
(`directory-rooms-equipment`) gives `ServiceProvider` parts: a `list<Room>` in a `jsonb` column.

1. **D-13 now covers rooms** — the list is replaced, never mutated, so a room write is a changed
   mapped field and the same flush checks and bumps `version` (ADR-0037 D4).
2. **D-14…D-18** (parts with a local `RoomId`; ≤ 20 rooms; names unique per place; allowed in every
   status, never gating `publish()`; an absent remove is a no-op) join D-1…D-13.
3. **Decision 10's consequence ("every write path answers `OptimisticLockException`") gains three
   paths:** add room and edit room → 409 re-rendered from the submitted form; remove room → 303 +
   flash.
4. **Decision 9 holds:** room writes record no event.

## Amendment, 2026-12-10 — D-19…D-22; `/places` is the second public reader

[ADR-0038](./0038-directory-map-osm-raster-tiles-through-an-nginx-cache-places-is-the-component.md) (`directory-map`) adds the public list and map at `GET /places`.

1. **D-19…D-22** join D-1…D-18:
   - **D-19 (viewport grammar, then clamp):** `bbox` = four parts `west,south,east,north`, each
     matching `GeoPoint`'s grammar (copied into `BoundingBox`, not reused), then **clamped** to the
     planet, rounded to 6 dp, `+ 0.0`. Anything malformed is dropped, never refused.
   - **D-20 (no crossing):** after clamping, `west ≤ east` and `south ≤ north`, else no viewport.
     The antimeridian is never crossed.
   - **D-21 (in view):** published (D-10) ∧ `south ≤ latitude ≤ north` ∧ `west ≤ longitude ≤
     east` — **edges inclusive** (`BETWEEN`). One fragment; item 5's radius starts from it.
   - **D-22 (order):** `published_at DESC, id DESC`. A republish (D-9) moves a place to the top.
2. **`/places` is the second public reader, under decision 11's column rules:** the one statement
   (`DbalPlaces::published()`) names its columns, filters `status = 'published'` in SQL and never
   selects `owner_id`, a handle, `rooms` or `description`. Bounds and `kind` are bound.
3. **Decision 5's consequence is realised:** the viewport is `latitude BETWEEN … AND longitude
   BETWEEN …` on the two doubles. Whether a btree is needed is measured (ADR-0038, *Measured*).
4. **The header's "`MapPort` waits for an inside caller" is answered:** there is still none (the
   browser asks nginx for tiles), so ADR-0038 decision 2 amends Constitution §3 to say so.

## Amendment, 2026-12-20 — the lifecycle's third copy, with `published_at` frozen

[ADR-0041](./0041-editorial-context-one-article-with-a-kind-frozen-first-published-date-and-slug-markdown-in-infrastructure.md)
(`editorial-articles`) copies decision 3's lifecycle a third time, into `Editorial`'s `Article`:
`Draft → Published ⇄ Unpublished`, own `ArticleStatus`, no base class, trait or shared enum.

1. **Like this ADR, publish has no gate** — every field is required at birth and on every revise.
2. **Unlike this ADR (and `Listing`), `published_at` never moves** (E-9): it is set by the first
   publish and kept on unpublish and on publish-again, because there it is a public fact — the date
   printed on a news item and the order of `/news`. D-9's "moved on publish-again" stands here; do
   not "align" the two.
3. The third state is called **Unpublished**, not *Withdrawn* — an article is not withdrawn from a
   market. Same shape, other words, other owners.

### Amendment, 2026-12-21 — a fourth state, `TakenDown`, copied again ([ADR-0042](./0042-moderation-a-roles-act-beside-ownerships-a-taken-down-state-a-moderator-never-makes-anything-public.md))

D-23…D-25 copy L-36…L-38: `ServiceProvider::takeDown()`/`reinstate()`, `publish()` refuses
`TakenDown`, `withdraw()` is a no-op on it. Still copied, not shared. D-11 counts `TakenDown`;
D-17 allows room writes in it. The admin take-down/reinstate is a new write path, so it answers
`OptimisticLockException` (303 + flash) like every other.

### Amendment, 2026-12-26 — photos: D-26…D-29, four more write paths, and what a conflict does not prove (`place-photos`)

A place gains up to ten photos ([spec](../specs/archive/place-photos/feature-spec.md); [plan](../specs/archive/place-photos/technical-plan.md)
D1–D12), as values in one `jsonb` column for the reasons of [ADR-0047](./0047-listing-photos-values-on-the-listing-changed-under-a-row-lock-erasure-deletes-files-first.md) decision 1. The photo types are
copies of Listing's (decision 1).

1. **D-26…D-29** join D-1…D-25:
   - **D-26:** an ordered list of at most 10 photos with distinct keys; the first is the cover.
   - **D-27:** the owner adds, removes and re-covers in every status, `TakenDown` included, and nothing else
     moves. A change that changes nothing writes nothing, so it cannot refuse somebody else's save.
   - **D-28:** a moderator may remove any photo in every status, and can neither add nor reorder.
   - **D-29:** a row never names files that a request has discarded.
2. **The guard is decision 10's `version`**, so `SELECT … FOR UPDATE` stays rejected here. An upload stores its
   files first and loads the place after: the slow decoding is then outside the window in which another save is a
   conflict, and that window is one `SELECT` and one `UPDATE`.
3. **Four more write paths answer `OptimisticLockException`:** the owner's add, remove and make cover, and the
   moderator's remove. Each is a 303 with a flash, and none retries, because the EntityManager is closed.
   The existing paths may now also be refused by a photo saved in between; their answers stand.
4. **`OptimisticLockException` does not prove that nothing was committed.** Doctrine throws the same class when the
   `COMMIT` itself fails, and then the row may name the new files. So a conflict on add **does not discard them**;
   the sweep does, if no row names them. A `\DomainException` does prove it, and there the files go at once.
5. **Decision 9 holds:** photo writes record no event.

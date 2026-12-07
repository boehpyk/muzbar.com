# Technical Plan: directory-provider-profile

> The *how*. Disposable. Written after the feature-spec is drafted, approved with it before any code.
> Follows DDD canonical order. Decisions are numbered **D1…** so ADR-0036 can cite them.

## Decisions

**D1 — `Directory` is its own context with one aggregate, `ServiceProvider`, and no cross-context
port.** Constitution §4 already names it. Nothing in this slice needs a fact another context owns:
the owner id comes from the session (`SecurityUser::id()`), there is no category, no listing, no
mail. So Directory's Domain imports only itself and `App\Domain\Shared` (`Clock`, `UuidIdShape`).
`DirectoryIsolationTest` (copied from `NotificationIsolationTest`) proves it. Item 8 (Billing) will
add Billing's *own* port into Directory, adapter in `Infrastructure/Directory/Integration` (ADR-0019
d.4) — nothing to scaffold now.

**D2 — Code says `ServiceProvider`, the UI says "place".** The Constitution names the aggregate; the
roadmap names the URL `/places/{id}` and the table `directory_service_provider`. One concept, two
registers, pinned in the glossary: PHP identifiers, tables and exceptions use *service provider*;
routes, templates and copy use *place* (route names `app_place_*`, controllers `PlaceController`,
`MyPlacesController` — Infrastructure, the UI's side). Never "studio" in code: a studio is one
`ProviderKind`.

**D3 — The lifecycle is `Listing`'s shape, copied, not shared; publish has no gate** (Q1).
`Draft → Published` and `Withdrawn → Published` by `publish()` (a no-op on a published place),
`Published → Withdrawn` by `withdraw()` (refused on a draft, no-op on withdrawn), nothing returns to
`Draft`, `publishedAt` null iff never published and moved forward on publish-again — D-9, L-12/L-16
word for word. Its own `ProviderStatus` enum (`draft|published|withdrawn`, `varchar(16)`,
`enum-type`), **no base class, no shared enum, no trait** (CLAUDE.md: structurally identical
aggregates share a shape, not behaviour). The difference that justifies the copy: `Listing::publish()`
runs L-2/L-9/L-13 because its schema can change under it; `ServiceProvider::publish()` checks only
D-2, because every required field is required **at birth** and refused on every revise. The docblock
says so, so nobody "aligns" them.

**D4 — Many places per owner, capped on a fact, no lock** (Q2). `ServiceProvider::register(…, int
$held, …)` throws `TooManyServiceProviders` when `$held >= MAX_PLACES` (10). `$held` =
`ServiceProviderRepository::countOwnedBy(OwnerId)` over **every** status. Read outside any lock:
two concurrent creates at 9 can make 11 — only a member racing themselves can, so it is accepted
with a `ponytail:` comment naming the upgrade (`pg_advisory_xact_lock(hashtext(owner_id))` around
count + insert), N-5's exact precedent. No unique index can express a count. **Owner 2026-12-07: 10; more places will cost money** — raising it per owner is a later Billing slice's change, not this one's.

**D5 — `GeoPoint` is a two-part VO, an embeddable over two `double precision` columns. No PostGIS.**

| Option | For | Against |
|---|---|---|
| **A. `latitude`/`longitude double precision`** *(chosen)* | The image stays `postgres:16-alpine` (ADR-0003/0004, no new extension without reason); Doctrine maps `float` natively, so `migration.make` stays empty (no custom type to re-diff); item 3's bbox is `latitude BETWEEN :s AND :n AND longitude BETWEEN :w AND :e` on a plain btree (declared in XML — no expression index, the DBAL re-diff footgun); item 5's radius is a bbox prefilter + haversine in SQL. A few thousand places on one box. | Two columns instead of one; antimeridian-crossing boxes need two ranges (none in this market). |
| B. PostGIS `geography(Point)` | Real spatial index, `ST_DWithin`. | Swaps the Postgres image (a Constitution-row change), a custom DBAL type Doctrine diffs, an extension in every test DB — for a data set a btree serves. Upgrade path stays open: a later migration can derive a `geography` column from these two. |
| C. Integer microdegrees (`price`'s minor-units idea) | Exact. | Exactness buys nothing for a pin (6 dp ≈ 0.1 m); every trig read divides back; more code. |
| D. `numeric(9,6)` | Exact decimal. | Strings through PDO, slower trig, nothing gained after the VO rounds. |

The VO rounds to **6 decimals** (`round($x, 6)`, then `+ 0.0` to turn `-0.0` into `0.0`), so the
stored double reloads to the same float (PHP prints the shortest round-tripping repr). Range checks:
latitude `[-90, 90]`, longitude `[-180, 180]`, inclusive. Input is **decimal notation only** —
`/^-?[0-9]{1,3}(?:\.[0-9]+)?$/D` after `trim($raw, ' ')`, ≤ 32 bytes, no `/u` — so `1e1`, `0x1A`,
`.5`, `NAN`, `INF`, `,` and non-ASCII digits are refused by construction (`is_numeric()` accepts the
first two — mutation (i)). Mapped as an `<embeddable>` (ADR-0007's 2026-11-17 amendment, second use
after `Price`), readonly, hydrated by reflection — proved by a save → fresh-EM round trip. **Never
nullable** (Q9): Doctrine hydrates a null embeddable as an object of nulls, a `TypeError` on typed
readonly properties.

**D6 — Contact VOs and the consent tick are copied into Directory** (Q3 — owner 2026-12-07, Q4). `PhoneNumber` and
`TelegramHandle` are copied file-for-file into `Domain/Directory/ValueObject` with Directory's own
exceptions and DBAL types (`directory_phone_number`, `directory_telegram_handle`) — ADR-0019 d.2.
No mirror test (rules with two owners may diverge); each class docblock names its twin and says
*"copied, not shared — ADR-0036 D6"*. **Per-channel tick, ADR-0029's shape** (owner): each of
phone, Telegram, website has a `*_shown` boolean, off by default. **D-8** (L-18's twin): shown ⇒ a
handle, decided by the aggregate for every channel **before any assignment**. Display (L-19's twin)
is decided **in SQL** — `CASE WHEN phone_shown THEN phone END` per channel in `findPublished()` —
never by a PHP `if` on a raw handle; un-ticking hides on the next view and keeps the handle. The
rule is a copy, not an import, in a business context; `SellerProfile`'s docblock gains one line
pointing here so the twin is visible from both sides.

**D7 — `WebsiteUrl`: a closed ASCII whitelist, http(s) only.** `trim($raw, ' ')`; if no
`^[A-Za-z][A-Za-z0-9+.-]*:` scheme prefix, prepend `https://`; then
`^https?://` (case-insensitive) + host of dot-separated LDH labels (each `[A-Za-z0-9]([A-Za-z0-9-]{0,61}[A-Za-z0-9])?`,
at least two labels, last one alphabetic or `xn--…`) + optional `:[0-9]{1,5}` + optional
`[/?#]` followed by `[A-Za-z0-9\-._~:/?#\[\]@!$&'()*+,;=%]*`; `/D`, no `/u`; ≤ 200 bytes **after**
the prefix. Refuses every other scheme (`javascript:`, `data:`), whitespace, quotes, `<>`, `\`,
control bytes and non-ASCII (IDN must be punycode — ceiling named in the docblock). Stored as
validated (scheme case kept). Rendered `rel="nofollow ugc noopener"`, Twig-escaped, never `|raw`.

**D8 — No rate limiter.** Creating needs a verified account, and D-11 bounds what one account can
make. Edits are bounded by nothing and harm nothing. Add a `directory_place_write` limiter if
Sentry or the table ever shows abuse (`ponytail:` in `MyPlacesController`).

**D9 — No domain event.** No consumer: item 3's map reads the table; item 8 reads through a port at
request time. A `ServiceProviderPublished` with no listener is scaffolding. ADR-0008's
dispatch-after-commit question therefore does not arise; there is no `RecordsEvents` on the class.

**D10 — Writes are flushes guarded by an optimistic `version`; no lock, no full-row UPDATE.**
Every write touches one aggregate and reads no foreign fact, so no `holdSteady()` (ADR-0019 d.5
binds writes of a `Listing` only) and no tree lock. But D-8 now spans **two columns per channel**,
so `SellerProfile`'s two-tab bug applies: a flush names only changed columns, and two saves whose
loads both precede either commit can merge into `phone_shown = true, phone = NULL`. (A save whose
load follows the other's commit is safe: every column it does not write already equals its form.)

| Option | Verdict |
|---|---|
| Full-row `UPDATE` (`SellerProfile`'s fix) | **Rejected here.** This row also holds `status`/`published_at`: a revise loaded before a concurrent withdraw would write `status = 'published'` back — silently republishing. Writing only the revise-owned columns needs a second write path beside publish-in-the-same-save. |
| `SELECT … FOR UPDATE` on load | Needs a transaction spanning load → flush, i.e. a new transactional port, and DBAL `transactional()` + `clear()` to survive domain refusals (the `wrapInTransaction` footgun). Too much for a two-tab race. |
| **Doctrine optimistic lock** *(chosen)* | `<field name="version" type="integer" version="true"/>`, `version integer NOT NULL`. Every UPDATE adds `WHERE version = :loaded` and bumps it; the interleaved second save gets `OptimisticLockException` → **409**, nothing written, the first save stands. Native, one column, no SQL of ours, guards status and channels alike. |

Cost: `ServiceProvider` holds `private int $version = 1;` with no reader and no rule — a concurrency
token Doctrine owns (no import, so Domain purity holds; its docblock says so). The exception closes
the EM, so the 409 re-renders from the submitted data, never through it (D9 of seller-contact-handles).
**D-13** names it: *a save never lands on a load that another save has overtaken.* Not done: a
version in the form (stale-tab lost-update protection across minutes) — the second form simply wins
wholesale, which keeps every invariant; add it if owners complain (`ponytail:`).

**D11 — One 404 for everything not public; the public read never selects `owner_id`** (D-10, D-12;
ADR-0021 d.10's rule in a new context). `DbalPlaces::findPublished()` names its columns, filters
`status = 'published'` in SQL, answers a malformed id with no statement. The owner routes 404
someone else's place (never `AccessDenied`, which would run the entry point and overwrite the
stashed target — listing-wizard footgun). No route `requirements` anywhere.

**D12 — Owner pages live under `/my-places`.** `^/places/` must stay public, and mixing
`/places/new` with `/places/{id}` makes "new" a route-ordering question and an id that is not
malformed. `access_control: { path: ^/my-places(/|$), roles: ROLE_USER }` (anchored, like
`/sell`) + `#[IsGranted('ROLE_USER')]` on the controller. No `ROLE_BUSINESS` (ADR-0005 amendment):
any verified member may own places; ownership (D-2) is the permission.

## Domain layer (pure PHP) — `App\Domain\Directory`

- **Aggregate `Entity/ServiceProvider`** (`final class`, plain `private` properties — ADR-0007):
  `id`, `ownerId`, `kind`, `name`, `description`, `address`, `point` (`GeoPoint`), `phone`,
  `telegram`, `website` (each nullable), `phoneShown`, `telegramShown`, `websiteShown`, `status`,
  `publishedAt`, `version` (D10).
  - `const int MAX_PLACES = 10;`
  - `static register(ServiceProviderId, OwnerId, int $held, ProviderKind, ProviderName,
    ProviderDescription, ProviderAddress, GeoPoint, ?PhoneNumber, bool $showPhone, ?TelegramHandle,
    bool $showTelegram, ?WebsiteUrl, bool $showWebsite): self` — D-11 → D-8 → construct a `Draft`.
  - `revise(OwnerId $by, ProviderKind, ProviderName, ProviderDescription, ProviderAddress, GeoPoint,
    ?PhoneNumber, bool, ?TelegramHandle, bool, ?WebsiteUrl, bool): void` — D-2 → D-8 (phone →
    Telegram → website) → replace all (in every status). D-8 is one private static check shared by
    both, run before any assignment.
  - `publish(OwnerId $by, \DateTimeImmutable $now): void` — D-2 → no-op if published → assign.
  - `withdraw(OwnerId $by): void` — D-2 → refused on draft → no-op if withdrawn → assign.
  - `isOwnedBy(OwnerId): bool`, readers for every field.
  - Docblock: the D-series, D3's "same shape as `Listing`, no gate, on purpose", D9's "no events".
- **Invariants (new `D-` series):**
  - **D-1** — the owner is fixed at birth; no method changes it.
  - **D-2** — only the owner revises, publishes or withdraws; checked **first** in each method
    (`NotTheOwner`). The HTTP answer is 404 (D11).
  - **D-3** — name: 2–100 characters (`mb_strlen`) after `trim($raw, ' ')`; no `\p{Cc}`; valid UTF-8.
  - **D-4** — description: 0–5000 after `trim($raw, " \t\n\r")`; only `\t\n\r` of `\p{Cc}`; valid UTF-8.
  - **D-5** — address: 3–200 after `trim($raw, ' ')`; no `\p{Cc}` (one line); valid UTF-8.
  - **D-6** — point: latitude ∈ [−90, 90], longitude ∈ [−180, 180], decimal notation, rounded to
    6 dp, never `-0` (D5).
  - **D-7** — kind ∈ {studio, rehearsal space, shop}; exactly one.
  - **D-8** — each channel optional; phone (E.164, ADR-0029's rule), Telegram (ADR-0029's rule),
    website (D7). Each has a `shown` tick: **shown ⇒ a handle** (L-18's twin), decided before any
    assignment; a handle may be held unshown. A handle is public only while its place is published
    **and** its tick is on — decided in SQL on every read, never copied (L-19's twin, D6).
  - **D-9** — lifecycle `Draft → Published ⇄ Withdrawn` (D3); `publishedAt` null iff never published.
  - **D-10** — a place is public iff `Published` (no expiry). Kept by the one public read, in SQL.
  - **D-11** — an owner holds at most `MAX_PLACES` places, every status counted; decided by
    `register()` on a count, no lock (D4).
  - **D-12** — no public read selects `owner_id` (privacy as a column never read).
  - **D-13** — a save never lands on a load another save has overtaken (the `version` check, D10) —
    so D-8 cannot be split across columns by two concurrent saves.
- **Value objects** (`final readonly`):
  - `ServiceProviderId`, `OwnerId` — `use UuidIdShape;` + `malformed()` hook → `InvalidServiceProviderId`
    / `InvalidOwnerId`. Both join `UuidIdShapeTest`'s ring.
  - `ProviderKind` (enum, `Studio`, `RehearsalSpace`, `Shop`; backing values `studio`,
    `rehearsal_space`, `shop`) with `label(): string` (*Studio*, *Rehearsal space*, *Shop*) — the
    template's words live with the enum, not in Twig.
  - `ProviderStatus` (enum `Draft`, `Published`, `Withdrawn`).
  - `ProviderName`, `ProviderDescription`, `ProviderAddress` — `fromString()`, `MAX_LENGTH` constants
    for the columns, `ListingTitle`/`ListingDescription`'s `\p{Cc}` rules but **`trim` with an
    explicit list** (never PHP's default, which eats `\0`).
  - `GeoPoint` — `fromInput(string $latitude, string $longitude)`, `latitude(): float`,
    `longitude(): float`, `equals()`. Latitude parsed and checked first.
  - `PhoneNumber`, `TelegramHandle` — copies (D6). `WebsiteUrl` — D7.
- **Exceptions:** `InvalidServiceProviderId`, `InvalidOwnerId`, `InvalidProviderKind`,
  `InvalidProviderName`, `InvalidProviderDescription`, `InvalidProviderAddress`, `InvalidGeoPoint`
  (`::latitude()`, `::longitude()`, `coordinate(): string` for field mapping), `InvalidPhoneNumber`,
  `InvalidTelegramHandle`, `InvalidWebsiteUrl`, `NotTheOwner`, `ServiceProviderNotFound`,
  `ServiceProviderNotPublished`, `TooManyServiceProviders`, `ContactChannelEmpty` (`::phone()`,
  `::telegram()`, `::website()`, `channel(): string` — copied from Listing's, plus website).
  **Fixed messages, no input echoed.**
- **Domain events:** none (D9).
- **Port `Port/ServiceProviderRepository`:** `nextIdentity(): ServiceProviderId`,
  `find(ServiceProviderId): ?ServiceProvider`, `save(ServiceProvider): void`,
  `countOwnedBy(OwnerId): int`. Clock: `App\Domain\Shared\Port\Clock`.

## Application layer — `App\Application\Directory`

- **Commands** (`final readonly`, strings in, **no defaults**):
  - `RegisterServiceProvider(ownerId, kind, name, description, address, latitude, longitude, phone,
    bool showPhone, telegram, bool showTelegram, website, bool showWebsite, bool publish)`
  - `ReviseServiceProvider(serviceProviderId, ownerId, …the same…, bool publish)`
  - `WithdrawServiceProvider(serviceProviderId, ownerId)`
- **Handlers:**
  - `RegisterServiceProviderHandler` — parse in form order (kind → name → description → address →
    point → phone → Telegram → website; blank channel after `trim(' ')` → null) → `countOwnedBy()`
    (`ponytail:` D4) → `register()` (D-8 inside) → `publish($owner, clock->now())` when asked → `save()`.
    Returns the new id (string) for the redirect. One flush = one transaction.
  - `ReviseServiceProviderHandler` — parse ids (malformed → `ServiceProviderNotFound`) → `find()` ??
    `ServiceProviderNotFound` → parse fields → `revise()` → `publish()` when asked → `save()`
    (may throw Doctrine's `OptimisticLockException` — the controller's to map, D10).
  - `WithdrawServiceProviderHandler` — `find()` → `withdraw()` → `save()`.
  - Call-site comment in each: *no `holdSteady()` — this context reads no catalog fact (D10)*.
- **Idempotency:** publish/withdraw no-ops make a double-submit harmless; a double-submitted create
  makes two drafts (accepted — PRG + the cap; no idempotency key).

## Infrastructure layer

- **Persistence** (`Infrastructure/Directory/Persistence/Doctrine/`):
  - `mapping/ServiceProvider.orm.xml` — table `directory_service_provider`; `id` (`directory_service_provider_id`,
    `<generator strategy="NONE"/>`), `owner_id` (`directory_owner_id`), `kind` (`string`, 16,
    `enum-type`), `name` (`directory_provider_name`, 100), `description` (`directory_provider_description`,
    5000), `address` (`directory_provider_address`, 200), `<embedded name="point" class="…\GeoPoint"
    use-column-prefix="false"/>`, `phone` (16, nullable), `phone_shown` (boolean), `telegram` (32,
    nullable), `telegram_shown` (boolean), `website` (200, nullable), `website_shown` (boolean),
    `status` (`string`, 16, `enum-type`), `published_at` (`datetimetz_immutable`, nullable),
    `version` (`integer`, `version="true"`). Index `idx_directory_service_provider_owner (owner_id)` — "Your places" and D-11's count.
  - `embeddable/GeoPoint.orm.xml` (sibling of `mapping/`, ADR-0007 amendment 2) — `latitude float`,
    `longitude float`, not nullable.
  - `Type/` — `ServiceProviderIdType`, `OwnerIdType`, `ProviderNameType`, `ProviderDescriptionType`,
    `ProviderAddressType`, `PhoneNumberType`, `TelegramHandleType`, `WebsiteUrlType`, registered as
    `directory_<concept>` in `doctrine.yaml`. Hydration re-parses the stored canonical form.
  - `DoctrineServiceProviderRepository` — implements the port (UUIDv7 via `Uuid::v7()`, as the other
    repositories), does not extend `ServiceEntityRepository`.
  - `DbalPlaces` (read model, DBAL only — a GET never loads an aggregate it could flush):
    - `findPublished(string $id): ?PublicPlace` — malformed → null, no statement; else
      `SELECT id, kind, name, description, address, latitude, longitude,
      CASE WHEN phone_shown THEN phone END AS phone, CASE WHEN telegram_shown THEN telegram END AS
      telegram, CASE WHEN website_shown THEN website END AS website, published_at
      FROM directory_service_provider WHERE id = :id AND status = 'published'` — a handle reaches PHP
      only when ticked (D6).
    - `ownedBy(string $ownerId): list<OwnedPlace>` — `id, kind, name, status` `WHERE owner_id = :owner
      ORDER BY id DESC` (UUIDv7 = creation order; no `created_at` column).
    - `findOwned(string $id, string $ownerId): ?EditablePlace` — the edit prefill; null for unknown,
      malformed, or someone else's (`WHERE id = :id AND owner_id = :owner`) → one 404. Raw handles +
      ticks: the owner sees their own.
    - Own `@phpstan-type` per shape (phpstan cannot intersect shapes).
- **`doctrine.yaml`:** blocks `Directory` (`…/Directory/Persistence/Doctrine/mapping`, prefix
  `App\Domain\Directory\Entity`) and `DirectoryValueObjects` (`…/embeddable`, prefix
  `App\Domain\Directory\ValueObject`); eight `dbal.types`.
- **HTTP / UI** (`Infrastructure/Directory/Http/Controller/`):
  - `MyPlacesController` (`#[Route('/my-places')]`, `#[IsGranted('ROLE_USER')]`):
    `GET /my-places` (`app_places_mine`), `GET|POST /my-places/new` (`app_place_new`),
    `GET|POST /my-places/{id}/edit` (`app_place_edit`), `POST /my-places/{id}/withdraw`
    (`app_place_withdraw`, CSRF token id `withdraw-place-{id}`, checked **before** ownership → 403).
    Owner id **only** from the token's `SecurityUser::id()`. Exceptions → field errors (failure
    contract), 422; `ContactChannelEmpty` → its channel's field, 422; `OptimisticLockException` →
    409 root error, re-rendered from the submitted data (D10); `NotTheOwner|ServiceProviderNotFound` → 404; `TooManyServiceProviders` → root
    error 422; `ServiceProviderNotPublished` → flash + 303. Success: create-draft → 303
    `/my-places`; publish → 303 `/places/{id}`; revise → 303 `/my-places`.
  - `PlaceController` — `GET /places/{id}` (`app_place_show`), no `#[IsGranted]`, no
    `access_control`, no `requirements`; `findPublished() ?? throw createNotFoundException()`.
  - **Form** `Infrastructure/Directory/Form/ServiceProviderFormType` — `kind` (`ChoiceType`,
    expanded, choices from `ProviderKind::cases()`, `invalid_message` = the contract's text);
    `name`, `address`, `phone`, `telegram`, `website` (`TextType`), `description` (`TextareaType`),
    `show_phone`, `show_telegram`, `show_website` (`CheckboxType`, *"Show on my place's page"*,
    beside its field, unticked by default),
    `latitude`, `longitude` (`TextType` rendered with `type="number" step="any" min/max` and
    `inputmode="decimal"` — **not `NumberType`**, whose locale transformer would be a second parser;
    AC-12 proves the raw string reaches the VO); **`trim: false` on every text field** (Symfony's
    trim strips control characters — ADR-0029's footgun); no `Length`/`Regex` constraints (the VOs
    are the only bound); `allow_extra_fields: true` (a posted `owner_id` is ignored, not a 422).
    Buttons `save` and `publish` (`SubmitType`); `publish` hidden on a published place.
  - **Templates** `templates/directory/`: `show.html.twig` (public; `<title>` = name; contact list;
    *"Contact details are provided by the business; muzbar does not verify them."*; OSM link
    `https://www.openstreetmap.org/?mlat={lat}&mlon={lng}#map=17/{lat}/{lng}` with
    `rel="nofollow noopener"`; description via `|nl2br` on the **escaped** text), `mine.html.twig`,
    `form.html.twig` (new + edit; help line *"Everything except unticked contact details is public
    once you publish it."*; under the channels, each one's status after saving — *"Shown on your
    place's page"* / *"Not shown"*; coordinate help *"Right-click the spot on openstreetmap.org → Show address, and copy
    the two numbers."*). All extend `base.html.twig` (public styles, Umami — no token URLs here).
  - **Layout** `base.html.twig` `auth_nav`: "Add Studio" — signed in `path('app_place_new')`, guest
    `path('app_login', {_target_path: path('app_place_new')})` + `data-auth-overlay` (the Profile
    shape). Placed after "Sell Gear".
  - **Styles** `assets/styles/_directory.scss` (imported by `public.scss`): `.place`, `.place-contact`,
    `.place-list` — minimal, additive. No new JS, no Stimulus controller, so no Dockerfile `ls` line.
- **Security** `security.yaml`: `- { path: ^/my-places(/|$), roles: ROLE_USER }` with the usual
  anchored-prefix comment.
- **DI** `services.yaml`: `ServiceProviderRepository` → `DoctrineServiceProviderRepository`; the
  three handlers are picked up by the existing Application autowiring.
- **Async / schedule / external:** none.

## Interface boundary & input contract

| Surface | Accepts | Rejects |
|---|---|---|
| `GET /places/{id}` | any string id; public | non-published / unknown / malformed → one 404 |
| `GET /my-places` | `ROLE_USER` | anonymous → `/login` |
| `GET\|POST /my-places/new` | `service_provider_form[kind\|name\|description\|address\|latitude\|longitude\|phone\|telegram\|website\|_token]` + `save` or `publish`; extra fields ignored | per failure contract, 422; cap 422; anonymous → `/login` |
| `GET\|POST /my-places/{id}/edit` | as above, own place only | someone else's / unknown / malformed → 404 |
| `POST /my-places/{id}/withdraw` | `_token` for `withdraw-place-{id}` | bad token 403 (first); not own → 404; draft → flash |
| `GeoPoint::fromInput` | `^-?[0-9]{1,3}(\.[0-9]+)?$`, ≤ 32 bytes, in range | everything else |
| `WebsiteUrl::fromInput` | D7 | everything else |

## Data & migrations

- **New table** `directory_service_provider` (generated by `make migration.make`):
  `id uuid PK`, `owner_id uuid NOT NULL`, `kind varchar(16) NOT NULL`, `name varchar(100) NOT NULL`,
  `description varchar(5000) NOT NULL`, `address varchar(200) NOT NULL`,
  `latitude double precision NOT NULL`, `longitude double precision NOT NULL`,
  `phone varchar(16) NULL`, `phone_shown boolean NOT NULL`, `telegram varchar(32) NULL`,
  `telegram_shown boolean NOT NULL`, `website varchar(200) NULL`, `website_shown boolean NOT NULL`,
  `status varchar(16) NOT NULL`, `published_at timestamptz(0) NULL`, `version integer NOT NULL`;
  `idx_directory_service_provider_owner (owner_id)`. No FK (ADR-0009), no CHECK (the aggregate is
  the only writer; a hand-written CHECK on a mapped table re-diffs — ADR-0021 d.8; D-8 has no CHECK,
exactly as `listing_seller_profile`'s L-18). **No column `DEFAULT`** on the ticks, also as
`listing_seller_profile`: the table is new (nothing to backfill) and the aggregate always writes the
value, so a database default would be a second definition of "off". **No spatial
  index yet** — item 3 adds the bbox index with its query and its `EXPLAIN`.
- **No backfill**, no change to any existing table. Deploy: migrate before (or with) the code.
- **GDPR / erasure:** the row holds what a business chose to publish, but a sole trader's phone is
  personal data → `directory_service_provider` joins ADR-0009's erasure list. No log line carries a
  channel (fixed exception messages).

## Test plan

- **Domain unit (no kernel):** `GeoPointTest` (AC-1/2, a source scan for `is_numeric`/`/u`),
  `ProviderNameTest`/`ProviderDescriptionTest`/`ProviderAddressTest` (AC-3),
  `Directory/PhoneNumberTest`, `Directory/TelegramHandleTest` (AC-4 — the seller-contact-handles
  lists copied as data providers), `WebsiteUrlTest` (AC-4), `ServiceProviderTest` (AC-5…AC-9),
  `UuidIdShapeTest` ring +2, `DirectoryIsolationTest` (AC-25); `ServiceProviderTest` also AC-9a.
- **Persistence:** `ServiceProviderPersistenceTest` — save → fresh EM → load equals (the readonly
  embeddable's reflection hydration, ADR-0007 amendment 3; `-0` and rounding survive; ticks
  persist), and AC-18a's two-EntityManager race (both load, A flushes, B's flush throws, row is A's).
- **Functional (DAMA):** `MyPlacesTest` (AC-10…AC-19, AC-27 — with `ClearsRateLimiters` for the
  login), `PublicPlaceTest` (AC-20…AC-24, AC-20a's SQL-text assertion; 404 parity compares normalised bodies, the `ReadsListingPages`
  approach), `LoginOverlayMarkupTest` + an intended-action case (AC-26). A `DirectoryFactory`
  (Foundry) that goes through `register()`/`publish()` with `held: 0`, saved through the repository.
- **Performance:** statement counts only (AC-18, AC-23); every read is a PK or `owner_id` lookup.

## Risks / open questions

1. **Coordinates typed by hand are error-prone** (swapped, or a comma from a Swedish keyboard). The
   VO refuses the obvious; a swapped pair inside both ranges (57/11 vs 11/57) cannot be caught —
   item 3's pin picker is the real fix. The OSM link on the public page lets the owner check.
2. **Null Island** (`0, 0`) is accepted — the form has no default, so only a deliberate entry makes
   it. Refuse it if real data shows otherwise.
3. **Impersonation / unverified businesses** — anyone can register "Abbey Road Studios". The
   not-verified note is the honest answer now; moderation is an admin slice.
4. **`ProviderKind` labels in English only**, like the rest of the UI.
5. **ADR work (T0):** **new ADR-0036** — *Directory context: `ServiceProvider` with a copied
   lifecycle, `GeoPoint` as two doubles, copied contact tick guarded by a version* (D1–D12 with
   alternatives); amendments: **ADR-0005** (no `ROLE_BUSINESS` in Phase 3, ownership is the
   permission; enum case left — Q8), **ADR-0009** (erasure list + `OwnerId` is the fourth local name
   for a user id), **ADR-0015** (`/my-places` protected, "Add Studio" trigger), **ADR-0029**
   (cross-reference: same tick shape, copied into a business context; and why Directory guards the
   two-column rule with a `version` instead of the full-row `UPDATE` — D10). ADR-0007 needs **no**
   amendment — `GeoPoint` is its 2026-11-17 amendment's rule applied (ADR-0036 says so).
   Constitution unchanged (§4 already lists Directory/`ServiceProvider`; §3's `MapPort` waits for an
   inside caller — none here).

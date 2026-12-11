# ADR-0007: Persistence conventions for Domain aggregates

- **Status:** Accepted
- **Date:** 2026-07-26
- **Established by** the `identity-user-password-auth` slice — the first Domain code and the first
  migration in the repository.
- **Implements** [Constitution §4.2](../constitution.md) (Domain imports nothing external) in the one
  place where that rule is hardest to keep: the ORM.

## Context

`identity-user-password-auth` had to persist the first aggregate this codebase has ever had. Every
decision it made about *how* — mapping format, value-object storage, identity generation, table
naming — becomes the default the six remaining bounded contexts (`Catalog`, `Listing`, `Directory`,
`Billing`, `Notification`, `Search`) inherit by imitation. Getting it wrong once is cheap; getting it
wrong and then copying it seven times is a rewrite.

The forcing constraint is Constitution §4.2: `Domain` may import nothing external. Doctrine's default
and best-documented mapping driver is PHP attributes — and an `#[ORM\Entity]` attribute on
`App\Domain\Identity\Entity\User` is a `use Doctrine\ORM\Mapping as ORM;` statement inside the Domain
layer. The most idiomatic Symfony choice is, here, a direct violation of the architecture.

A second pressure came from the Symfony skeleton itself. `config/packages/doctrine.yaml` shipped an
`App` → `%kernel.project_dir%/src/Entity` attribute mapping pointing at a directory containing
nothing but a `.gitignore`. Left in place it is a loaded trap: `make:entity`, every tutorial and every
reflex would put entities in `App\Entity` with ORM attributes on them — a namespace outside all three
hexagonal layers.

## Decision

**1. Mapping is XML, one file per aggregate, living in that context's `Infrastructure` layer.**

`src/Infrastructure/<Context>/Persistence/Doctrine/mapping/<Aggregate>.orm.xml`, declared with
`prefix: 'App\Domain\<Context>\Entity'`. XML is chosen precisely because it is the only driver that
keeps the metadata *physically outside* the class, leaving the aggregate a plain PHP object that some
other persistence mechanism could map instead. `validate_xml_mapping: true` stays on, so a malformed
mapping fails at cache warm-up rather than at runtime.

**2. The skeleton's `App` → `src/Entity` mapping is removed, not merely left unused,** and
`src/Entity/` is deleted. Removing the temptation beats documenting it.

**3. One `doctrine.orm.mappings` block per bounded context,** named for the context.

**4. Value objects map through custom DBAL types, not embeddables.** Each type lives in
`Infrastructure/<Context>/Persistence/Doctrine/Type/` and is registered under `doctrine.dbal.types`
with a `<context>_<concept>` name. Embeddables were considered and rejected: every VO here is a single
value in a single column, so an embeddable demands its own mapping document per one-field object and
still cannot express a single-column unique index cleanly.

**5. Identity is application-assigned UUIDv7, minted by `Repository::nextIdentity()`,** with
`<generator strategy="NONE"/>`. Never a database sequence or auto-increment for aggregate roots.

**6. Tables are named `<context>_<aggregate>`, singular** — `identity_user`, later
`catalog_category`, `listing_listing`. **Every table and column name is spelled out explicitly** in
the XML rather than derived by the naming strategy.

**7. Repository adapters implement the Domain port and do not extend `ServiceEntityRepository`.** The
`EntityManagerInterface` is a collaborator, not a parent. The adapter is also the only place allowed
to translate a database failure into a domain exception — `UniqueConstraintViolationException` becomes
`EmailAlreadyRegistered` inside `save()`.

**8. Column *types* are chosen as deliberately as column names.** Decision 6 already refuses to let the
naming strategy derive a name; the same applies to the physical type, which a driver default will
otherwise pick for you. Two consequences established by the first slice:

- **JSON columns are `jsonb`, not textual `json`.** The DBAL custom type extends
  `Doctrine\DBAL\Types\JsonbType` (not `JsonType`, whose PostgreSQL default is textual `json`), so the
  storage shape lives in the one class that knows how the value is encoded and every future mapping
  reaching for that type inherits it. Do **not** use the `jsonb` column option in the XML instead —
  DBAL deprecated that path in favour of the type.
- **Timestamps are whole-second, and the `Clock` port says so.** `datetimetz_immutable` formats
  through PostgreSQL's `'Y-m-d H:i:sO'`, so the *type* discards microseconds before column precision is
  ever consulted — widening a column to `TIMESTAMP(6)` changes nothing. Rather than let the Domain hold
  precision that persistence silently drops, `Clock` mandates whole seconds and `SystemClock` truncates
  once, at the source.

## Alternatives

- **ORM attributes on Domain classes.** The idiomatic Symfony choice, and the one every tutorial
  teaches. Rejected outright: it is a `use Doctrine\...` in `Domain/`, which Constitution §4.2 forbids
  and Deptrac now fails the build over. This is the single decision most likely to be "fixed" back by
  a future contributor who has not read this ADR.
- **A separate persistence model with hand-written hydration** (Domain entities mapped to plain
  `*Record` classes). Maximum purity, and genuinely used in large systems. Rejected as disproportionate
  for a one-person project: it doubles the class count per aggregate and hand-written hydration is
  exactly the kind of boilerplate that rots. XML gets ~95% of the isolation for ~5% of the cost.
- **YAML mapping.** Also external to the class, but deprecated and removed in Doctrine ORM 3.
- **Embeddables for value objects.** See decision 4.
- **Textual `json` for the roles column.** Doctrine's PostgreSQL default, and therefore what you get by
  not deciding. Rejected: `jsonb` parses once on write and stores a normalised binary form, so
  containment (`@>`) and GIN indexes are available the day an admin screen needs "every user holding
  `ROLE_ADMIN`", whereas textual `json` keeps the raw bytes and reparses on every read.
- **`TIMESTAMP(6)` plus a microsecond-aware DBAL type,** preserving sub-second precision instead of
  truncating. Rejected as disproportionate: it means a custom datetime type for every timestamp column
  in seven contexts, to keep precision no domain rule here asks for. A context that genuinely needs
  sub-second granularity must widen the column *and* supply that type deliberately — and change the
  `Clock` contract, which is the point at which someone has to think about it.
- **Database-generated identity (`IDENTITY`/sequence).** Simpler on the surface, but the aggregate is
  then invalid until it has met a transaction — it cannot raise an event carrying its own id, and it
  cannot be discarded on a validation failure without a wasted round trip. `identity_generation_
  preferences` is left in the config for future aggregates that genuinely want it.
- **Random UUIDv4 keys.** Rejected on index physics: v4 ids scatter across the primary key's B-tree, so
  every insert dirties a different page, the buffer-cache hit rate collapses as the table grows, and
  page splits leave the index half empty. v7 leads with a millisecond timestamp, so inserts stay on the
  tree's right-hand edge. On a single VDS with finite RAM this is not academic.

## Consequences

- **Easy:** aggregates stay plain PHP and are unit-testable with no kernel and no database. Swapping
  Doctrine out is an Infrastructure job. Deptrac can enforce §4.2 mechanically because there is nothing
  in `Domain/` for it to forgive. Every new context has a template to copy.
- **Hard / watched:**
  - **XML has no IDE autocomplete and no compiler.** A typo is caught at cache warm-up, not by the
    editor. `validate_xml_mapping: true` is load-bearing — do not turn it off.
  - **`make:entity` and `make:migration` reflexes now fight the architecture.** `make:entity` in
    particular will try to recreate `src/Entity`. It is not used in this project.
  - **Doctrine's UnitOfWork compares custom-typed values with `!==`.** Replacing a value object with an
    equal-but-distinct instance marks the entity dirty and emits a harmless UPDATE. Benign because our
    VOs are immutable and only replaced on real change — but it is exactly why a VO must never be
    mutated in place.
  - **Aggregate properties are plain `private`, not `readonly`,** even where nothing reassigns them:
    Doctrine hydrates by reflection and readonly properties still trip its refresh and proxy paths.
    Immutability from outside is guaranteed by the private constructor and the absence of setters.
  - **Two places now know each column's width** (the VO's `MAX_LENGTH` constant and the XML `length`).
    The constant is quoted where possible; where it cannot be, they must be changed together.
  - **A storage limit is now written into a Domain contract.** `Clock`'s whole-second clause exists
    because of how Doctrine writes timestamps — a persistence fact leaking upward into the Domain's
    vocabulary. It is stated as a *granularity* guarantee with the mechanics left to the adapter, which
    keeps `Domain/` free of Doctrine, but the honest reading is that this is a leak we accepted rather
    than one we avoided. The alternative was a Domain that holds precision the database silently
    discards, which makes timestamp equality depend on whether Doctrine happened to have the object
    cached. **Any hand-written `Clock` double must honour both clauses** — the first one written did
    not, and only accidentally passed because every call site fed it clean instants.

## Amendment, 2026-11-17 — a multi-part value object is an embeddable

Recorded by the `listing-draft` slice
([ADR-0019](./0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md), plan D6).

1. **Decision 4 is refined, not reversed.** Its rejection of embeddables was argued for single-value
   objects — a mapping document per one-field VO. `Price` (an amount in minor units and a
   `Currency`) is the first value object of **two** parts, and the reason does not apply: it is mapped
   as an `<embeddable>` (`price_amount bigint`, `price_currency varchar(3)` via `enum-type`), not as
   two loose fields on the aggregate and not as `jsonb`. **Single-value VOs stay custom DBAL types.**
2. **Embeddables need their own mapping block per context**, with prefix
   `App\Domain\<Context>\ValueObject` and directory `mapping/embeddable/`, because the aggregate
   block's prefix is `…\Entity`.
3. **Readonly embeddables are hydrated by reflection.** A `final readonly` VO is proved by a
   save → fresh-EntityManager load round trip before anything builds on it; if that ever fails, the
   fallback is two private fields on the aggregate, recorded in ADR-0019.

## Amendment, 2026-11-18 — a collection of value objects that must live in a typed table is persisted by the repository

Recorded by the `listing-attribute-values` slice
([ADR-0020](./0020-attribute-values-parts-of-listing-validated-against-catalog-schema-guarded-by-refusal.md), plan D2).

1. **A collection of value objects inside an aggregate that must be stored in its own typed table**
   (not `jsonb`, ADR-0014's shape) is held by the aggregate as one immutable value
   (`AttributeValues`), **persisted by the repository adapter** (delete the aggregate's rows, insert
   the current ones, in the caller's transaction) and **hydrated by a `postLoad` entity listener**
   that sets the property by reflection. **Never a Doctrine collection in the Domain** — that is a
   vendor import Deptrac rejects, and `orphanRemoval` inserts before it deletes.
2. **The child table is unmapped and excluded by `doctrine.dbal.schema_filter`**, so it has no
   Doctrine safety net; its migration is hand-written and its shape is guarded by a test. An
   EntityManager flush alone persists none of it — the repository is the only writer.

## Amendment, 2026-11-28 — a 1:1 aggregate of another context's root borrows that root's id

Recorded by the `seller-contact-handles` slice ([ADR-0029](./0029-seller-contact-handles-a-seller-profile-in-listing-derived-on-the-public-read.md), decision 2).

1. **`SellerProfile`'s identity is the `SellerId`** — mapped `<id name="sellerId" column="seller_id"
   type="listing_seller_id">` with `<generator strategy="NONE"/>`, and its repository has no
   `nextIdentity()`. When an aggregate exists at most once per root of another context, the PK *is*
   the one-per-root rule; a surrogate UUID plus a unique column would be a column with no reader.
2. Still no FK (ADR-0009). The first save is an INSERT that can race; a PK violation is the guard.

## Amendment, 2026-12-04 — a claim with no behaviour is an unmapped table, not an aggregate

Recorded by the `search-alert-match` slice ([ADR-0034](./0034-search-alert-matching-enqueue-only-listener-one-fragment-one-notice-derived-unsubscribe.md)).

1. **`notification_alert_notice` has no Domain class and no mapping.** It is a ledger of claims —
   `(subscriber_id, listing_id, noticed_at)`, PK on the first two — with no behaviour, no transition
   and no rule beyond its key. Its one writer is the `AlertNotices` port's DBAL adapter
   (`INSERT … ON CONFLICT DO NOTHING`). Like `listing_attribute_value` it is excluded by
   `schema_filter`, so `migration.make` and `schema:validate` cannot see it: a hand-written
   migration plus `AlertNoticeSchemaTest` (AC-24) are its only shape guard.

## Amendment, 2026-12-12 — a *nullable* multi-part value object is two nullable fields and a CHECK

Recorded by the `listing-location` slice ([ADR-0039](./0039-listing-location-a-grid-area-snapped-in-the-domain-optional-two-nullable-doubles.md), decision 6).

1. **The 2026-11-17 embeddable rule holds for required multi-part VOs only.** Doctrine cannot hydrate
   a null embeddable — it builds an object of nulls and the VO's constructor fails (ADR-0036 d.5). An
   *optional* multi-part VO (`?Location`) is therefore **two private nullable fields on the
   aggregate** (`?float $locationLatitude`, `$locationLongitude`, declared with a `null` default),
   written by one private method that sets both together and read only through a getter that
   composes the VO (`location(): ?Location`, via an `@internal` `fromStored()`). The fields are
   Doctrine's; the VO is the API.
2. **The pair is kept whole in the row by a hand-added `CHECK`** (`(a IS NULL) = (b IS NULL)`).
   DBAL does not introspect CHECK constraints, so `make migration.make` never re-diffs it — verified
   — but `schema:validate` cannot see it either: a schema test reading `pg_constraint` is its guard.
3. Not a single `jsonb`/`point` column: a later query on the parts would need an expression index,
   which DBAL re-diffs forever.

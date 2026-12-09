# Technical Plan: directory-rooms-equipment

> The *how*. Disposable. Written after the feature-spec is drafted, approved with it before any code.
> Follows DDD canonical order. Decisions are numbered **D1…** so ADR-0037 can cite them; invariants
> continue ADR-0036's **D-** series at **D-14**.

## Decisions

**D1 — Rooms are parts of `ServiceProvider`, not their own aggregate** (Q1). ADR-0017's test, run
honestly: a part leaves its parent when it has **its own references** or an **unbounded count**.

| Question | Rooms | Options (ADR-0017 → own aggregate) | Attribute values (ADR-0020 → part) |
|---|---|---|---|
| Does anything outside hold a reference to one? | No. The map (item 3) reads places; nothing reads a room alone. | Yes — listings point at option ids. | No — Search *reads* rows, holds no reference. |
| Bounded count? | Yes — a handful; capped at 20 (D-15). | No — a Brand list has thousands. | Yes — one per attribute in force. |
| Whose rules? | The place's: cap per place, names unique per place, changed only by the place's owner, public exactly when the place is. | Partly the option's own. | The listing's. |

**The booking question.** A future booking context would refer to a room — does that flip the answer
now? No. A booking would hold `(ServiceProviderId, RoomId)` (Evans: an outside object may refer to an
inner entity *through its root*) and would own its own rules (no overlaps, availability). The one rule
it would add to the place — "a room with future bookings cannot be removed" — is a guard read under
the remove handler, C-23's accretion shape. Promotion is forced only if rooms are written **often and
independently** (per-room calendars contending on the place's single `version`). YAGNI applies to the
aggregate; the cheap insurance is that `RoomId` is already a UUID (D2), so a later `jsonb` → table
migration keeps every id.

**D2 — `Room` is an inner entity with a local identity, modelled immutably.** `RoomId` (UUIDv7,
`UuidIdShape`, minted by `ServiceProviderRepository::nextRoomIdentity()` — the Domain cannot mint a
UUID itself). The reason is the UI, not speculation: a JS-free "edit room" page carries the room's
identity across a request boundary, and a **position** ("room 2") silently means a different room
once another tab removes room 1 — the `version` guards load-to-flush inside one request, never a form
left open. With an id, a stale edit is a `RoomNotFound` (404), never an edit of the wrong room.
`Room` is a `final readonly` class (id + fields); a revise **replaces** the room with a new instance
carrying the same id, in the same position. It lives in `Domain/Directory/Entity/` (it has identity)
and is not Doctrine-mapped. Only the aggregate builds rooms from fields (`addRoom`/`reviseRoom` take
fields, never a `Room`); `Room::reconstitute()` is `@internal` for the DBAL type.

**D3 — Storage: a `jsonb` column `rooms` on `directory_service_provider`, through one custom
`JsonbType`** (Q2).

| Option | For | Against |
|---|---|---|
| **A. `jsonb` on the row, `RoomListType extends JsonbType`** *(chosen)* | The `User`/`OAuthIdentity` precedent (ADR-0014). Replacing the list is a changed mapped field, so **the same flush checks and bumps `version`** (D4). The public page and every owner page stay **one statement**. No listener, no `schema_filter` entry, no unmapped table to shape-test. `migration.make` sees the column. | No SQL constraint on room contents (the aggregate is the only writer — as for every other column here). A cross-place query on rooms ("rates under X near me") would be unindexed `jsonb` — no such query exists or is planned. |
| B. ADR-0020's shape: unmapped `directory_room` table, repository delete-and-reinsert, `postLoad` hydration | Typed columns, CHECKs, indexable. | **Invisible to `version`**: a room-only save changes no mapped field, Doctrine issues no `UPDATE`, nothing is checked or bumped, and two tabs overwrite each other's rooms (the bug this repo already fixed once, ADR-0036 D10). Fixing it means a hand-written `UPDATE … SET version = version + 1 WHERE version = :loaded` beside every save, plus the listener, filter and shape test — for indexes nothing reads. ADR-0020 chose a table **because Search queries values by option id**; nothing queries rooms. |
| C. Doctrine `<one-to-many>` of mapped `Room` entities | Doctrine's own machinery. | `Collection` is `Doctrine\Common\Collections` — a vendor import in the Domain (Deptrac fails); cascades decide transactional semantics; the inverse side's changes do not bump the owner's version either. Rejected by ADR-0020 for the same reasons. |

Stored shape (pinned by AC-13): `[{"id": "<uuid>", "name": "…", "area": 25|null, "capacity": 5|null,
"rate": {"amount": 25000, "currency": "SEK"}|null, "equipment": "…"}]`, in display order. The JSON
keys are a storage format: renaming one strands every stored row, so the type is their **one
encoder and one decoder**.

**D4 — The `version` covers rooms because the list is replaced, never mutated** (D-13 extended). The
aggregate holds `private array $rooms` (`list<Room>`); every room write assigns a **new** array.
Doctrine's change detection compares a field's original and current value with `===`; for an array
of objects that is a per-element identity comparison, so any add/revise/remove is a change → one
`UPDATE … SET rooms = …, version = version + 1 WHERE id = :id AND version = :loaded`. A **no-op**
(removing an absent id, D-18) returns before assigning, so the field is identical and no `UPDATE`
follows (AC-14). Every write path
already answers `OptimisticLockException` (ADR-0036 consequence); the three new ones do too: add/edit
→ 409 re-rendered from the submitted form (the EM is closed), remove → 303 + flash.

**D5 — Equipment is one free text per room** (Q3). `RoomEquipment`: 0–2 000 characters after
`trim(" \t\n\r")`, `\t\n\r` allowed inside, any other `\p{Cc}` and invalid UTF-8 refused —
`ProviderDescription`'s rule, copied with a smaller bound. Rendered with escaped `nl2br`. Not a list
of items (a JS-free multi-input form for no gain until it is searched), not Catalog's schema (a
cross-context port + ADR for no facet). Trigger to revisit: equipment becomes a facet.

**D6 — `Price` and `Currency` are copied into Directory; no mirror test** (Q6). DirectoryIsolationTest
forbids importing Listing's. Copied file-for-file — integer minor units, string parsing, `,` or `.`
separator, 1…999 999 999 minor units, `Currency` `USD|EUR|SEK` with `minorUnits()` — with **one
deliberate divergence**: Directory's `InvalidPrice` messages are fixed and echo no input (ADR-0036's
rule for every Directory VO; Listing's echo the value). Each docblock names its twin and says
*copied, not shared — ADR-0037 D6*. **No `CurrencyMirrorTest` for this copy**: Search mirrors
Listing's enum because it reads Listing's `price_currency` column, a coupling at runtime; nothing
reads Directory's rate, so the two allow-lists are two owners' rules and may diverge (ADR-0036 D6's
argument for `PhoneNumber`). Mapped inside the `jsonb`, so no embeddable.

**D7 — The invariants (continuing ADR-0036).**

- **D-14** — rooms are parts of the place, reached only through it; each has a `RoomId` unique
  within the place, fixed at birth. Kept by the aggregate (it mints nothing; ids come from the port,
  UUIDv7 — unique by construction).
- **D-15** — a place holds at most `MAX_ROOMS = 20` rooms. Decided by `addRoom()` on **its own
  state** — no fact, no lock, and (unlike D-11) **no overshoot**: two concurrent adds at 19 are two
  flushes of one row, and the version refuses the second.
- **D-16** — room names are unique within the place, compared by `RoomName::key()`
  (`mb_convert_case(…, MB_CASE_LOWER_SIMPLE)`, 1:1 — the `İ` lesson); a revise excludes the room
  itself. Decided on own state, held under two tabs by the version. **No index, no lock** — the
  contrast with C-17, where options were separate aggregates and needed both.
- **D-17** — room writes are allowed in every status and never change `status`, `publishedAt` or a
  place field; `publish()` stays gate-free (zero rooms publishes — a shop).
- **D-18** — removing a room not in the list is a no-op (no reassignment, no write).
- **D-2** is checked **first** in every room method; **D-13** now covers rooms (D4).
- **D-10/D-12 unchanged:** rooms are public exactly when the place is, read in the same statement.

Method order: `addRoom` D-2 → D-15 → D-16 → assign; `reviseRoom` D-2 → `RoomNotFound` → D-16 →
replace in place; `removeRoom` D-2 → absent ⇒ return → remove. VO refusals happen in the handler
before the aggregate is called (form order).

**D8 — UI: per-room pages under `/my-places/{id}/rooms`, JS-free.** One form per room; the room list
lives on the existing edit page (`#rooms`), read from the **same** `findOwned()` row (budget stays
1). New controller `PlaceRoomsController` (`#[Route('/my-places/{id}/rooms')]`, `#[IsGranted]`,
covered by the existing anchored `^/my-places(/|$)` rule) — `MyPlacesController` is already long.
Same rules as ADR-0036 D11/D12: owner from the session only; someone else's / unknown / malformed is
one 404 via `DbalPlaces::findOwned()` **before** the handler; remove checks CSRF (`remove-room-<rid>`)
**before** ownership; GETs load no aggregate. Size, capacity and amount are `TextType` (the VO is the
only parser — `GeoPoint`'s lesson); currency is a `ChoiceType` over `Currency::cases()` (default
`EUR`, `invalid_message` = the contract's wording); `trim: false`, no constraints,
`allow_extra_fields: true`.

**D9 — No event, no limiter, no new port.** Nothing consumes a room event; the cap and the existing
account requirements bound abuse (ADR-0036 D8's `ponytail:` covers room writes too). The repository
port gains one method, `nextRoomIdentity()`.

**D10 — Lifecycle untouched.** Rooms can be added before publishing (the reason ADR-0036 Q1 kept a
draft state) and edited on a withdrawn place.

**D11 — Hydration goes through the VOs and fails loudly** (`OAuthIdentitySetType`'s rule). A stored
room that no longer parses — an unknown currency, a tightened bound, a wrong key shape — is a
`ValueNotConvertible`, never a silently dropped room. Cost: removing a currency or tightening a room
rule becomes a **data question first** (the `UAH` lesson) — recorded as a footgun.

**D12 — Migration: add with a default, then drop it.** `ALTER TABLE directory_service_provider ADD
rooms JSONB DEFAULT '[]' NOT NULL; ALTER TABLE … ALTER rooms DROP DEFAULT` — existing rows get `[]`,
and the mapping declares no default, so `migration.make` stays empty (a declared `jsonb` default risks
the introspection re-diff footgun). Window: old code inserting a place between migrate and the
container swap fails `NOT NULL` — seconds, accepted.

## Domain layer (pure PHP)

- **Aggregate changes — `ServiceProvider`:** `private array $rooms = [];` (`list<Room>`, Doctrine
  hydrates it through the type); `MAX_ROOMS = 20`; `addRoom(OwnerId $by, RoomId $id, RoomName $name,
  ?RoomArea $area, ?RoomCapacity $capacity, ?Price $hourlyRate, RoomEquipment $equipment): void`;
  `reviseRoom(OwnerId $by, RoomId $id, …same fields…): void`; `removeRoom(OwnerId $by, RoomId $id):
  void`; `rooms(): list<Room>`. Docblock gains D-14…D-18 and D4's "replace, never mutate" note.
  `register()` starts with `[]`.
- **Inner entity:** `Room` (`final readonly`: `id()`, `name()`, `area()`, `capacity()`,
  `hourlyRate()`, `equipment()`; `@internal static reconstitute(...)` used by the aggregate and the
  DBAL type).
- **Value objects:** `RoomId` (`UuidIdShape` + `InvalidRoomId`), `RoomName` (+ `key()`), `RoomArea`,
  `RoomCapacity` (`/^[0-9]{1,4}$/D` / `{1,3}`, no `/u`, after `trim(' ')`), `RoomEquipment`, and the
  copies `Price`, `Currency`.
- **Exceptions:** `InvalidRoomId`, `InvalidRoomName`, `InvalidRoomArea`, `InvalidRoomCapacity`,
  `InvalidRoomEquipment`, `InvalidPrice` (copy, fixed messages), `TooManyRooms`, `RoomNameTaken`,
  `RoomNotFound`. All fixed messages, no input.
- **Domain events:** none (D9).
- **Ports:** `ServiceProviderRepository::nextRoomIdentity(): RoomId`.

## Application layer

- **Commands** (no defaults; ids as strings; `$ownerId` from the session):
  `AddRoom(serviceProviderId, ownerId, name, area, capacity, rateAmount, rateCurrency, equipment)`,
  `ReviseRoom(serviceProviderId, roomId, ownerId, …same…)`, `RemoveRoom(serviceProviderId, roomId,
  ownerId)`.
- **Handlers:** `find()` (malformed place id → `ServiceProviderNotFound`) → `OwnerId` → parse in form
  order: name; blank (after `trim(' ')`) size/capacity → null; rate: blank amount → null (currency
  ignored), else `Currency::fromCode()` then `Price::fromDecimal()`; equipment → aggregate method →
  `save()`. Malformed room id → `RoomNotFound` (404). The parse is duplicated between Add and Revise
  (~8 lines), as Register/Revise do today. Comment at the save: *"the version guards rooms because the
  list is replaced (ADR-0037 D4)"*.
- **Idempotency:** a repeated remove is a no-op (D-18). A double-submitted add with the same name is
  refused by D-16 (sequential) or the version (concurrent) — no duplicate room either way.

## Infrastructure layer

- **Persistence:** `RoomListType` (`directory_room_list`, `extends JsonbType`, the one encoder/decoder
  of D3's shape; decode → `Room::reconstitute()` through every VO, any failure →
  `ValueNotConvertible`; messages never quote stored text); registered in `doctrine.yaml`;
  `ServiceProvider.orm.xml` gains `<field name="rooms" column="rooms" type="directory_room_list"
  nullable="false"/>` with a comment pointing at D4; `DoctrineServiceProviderRepository::
  nextRoomIdentity()`. Hand-edited migration per D12.
- **Read model:** `DbalPlaces::findPublished()` and `findOwned()` add `rooms` to their **existing**
  single statement and decode it with `$connection->convertToPHPValue($row['rooms'],
  RoomListType::NAME)` (one decoder); `PublicPlace`/`EditablePlace` gain `rooms: list<Room>`.
  `findPublished()` keeps its named columns, status filter and no `owner_id`.
- **HTTP / UI:** `PlaceRoomsController` (`new`, `edit`, `remove` — D8; maps refusals to fields:
  `InvalidRoomName|RoomNameTaken → name`, `InvalidRoomArea → area`, `InvalidRoomCapacity → capacity`,
  `InvalidPrice → rate` (`unsupportedCurrency` → `currency`), `InvalidRoomEquipment → equipment`,
  `TooManyRooms → root`; `NotTheOwner|ServiceProviderNotFound|RoomNotFound → 404`;
  `OptimisticLockException → 409 / flash`). `RoomFormType`. Templates:
  `directory/room_form.html.twig`; a `#rooms` section in `directory/form.html.twig` (edit only — a
  new place has no id yet: *"Save the place first, then add its rooms."*); a `place-rooms` section in
  `directory/show.html.twig`; rate display `{{ room.hourlyRate.toDecimalString }} {{
  room.hourlyRate.currency.value }} / hour`. A few lines in `_directory.scss`.
- **Async / schedule / external:** none.
- **DI wiring:** autowired; the type in `doctrine.dbal.types`.

## Interface boundary & input contract

| Route | Method | In | Out |
|---|---|---|---|
| `/my-places/{id}/rooms/new` | GET | — | 200 form; 404 not own |
| `/my-places/{id}/rooms/new` | POST | `room_form[name, area, capacity, rate, currency, equipment, _token]` | 303 `/my-places/{id}/edit#rooms`; 422; 409; 404 |
| `/my-places/{id}/rooms/{roomId}/edit` | GET/POST | same | same; 404 for unknown/malformed room |
| `/my-places/{id}/rooms/{roomId}/remove` | POST | `_token` | 303 `#rooms` (+ flash on race); 403 bad token; 404 |

All strings arrive raw (`trim: false`); the VOs are the only parsers; no route `requirements`.

## Data & migrations

- `directory_service_provider.rooms jsonb NOT NULL` (no default after the migration; existing rows
  `[]`). No index (nothing filters on rooms). No new table; the row is already on the erasure list.
- **Migrate before or with the code.**

## Test plan

- **Domain unit:** `RoomNameTest`, `RoomAreaTest`, `RoomCapacityTest`, `RoomEquipmentTest`,
  Directory `PriceTest`/`CurrencyTest` (Listing's lists copied as data + the `float` scan),
  `ServiceProviderRoomsTest` (AC-6…AC-12); `UuidIdShapeTest` ring + `RoomId`.
- **Persistence:** `RoomListTypeTest` / repository round trip on a fresh EM, stored-shape literal,
  version increments, no-op no `UPDATE`, loud hydration (AC-13…AC-16).
- **Feature:** `PlaceRoomsTest` (AC-17…AC-25, incl. the two-EntityManager races of AC-23 and the
  HTTP 409), `PublicPlaceTest` additions (AC-26…AC-28).
- **Performance:** statement budgets only (AC-24, AC-27); no search path touched.

## Risks / open questions

- **The `===` change detection is load-bearing** (D4). A future refactor that mutates the list in
  place (it cannot while `Room` is readonly and the array is reassigned, but a `Rooms` collection
  class with a mutable inner array could) would make room writes invisible to Doctrine. AC-14 and
  mutation (i) are the guard.
- **Row size:** 20 rooms × 2 000 chars ≈ up to ~200 KB of `jsonb` per place, TOASTed; the public page
  reads it whole. Fine at Directory's scale; `ponytail:` at the cap names the ceiling.
- **Hydration is all-or-nothing** (D11): one bad stored room takes the place's pages down. Accepted
  (loud > silent); a currency removal or rule tightening gets a pre-deploy row check.
- **ADR needed: yes — ADR-0037** *"Rooms are parts of `ServiceProvider`, an inner entity with a local
  id, stored as `jsonb` so the version guards them; equipment is free text; `Price` copied
  unmirrored."* Amendments: **ADR-0036** (D-13 covers rooms; D-14…D-18; the room write paths answer
  `OptimisticLockException`), **ADR-0017** and **ADR-0020** (cross-reference: the parts test's third
  run and why the storage differs), **ADR-0019** (a third `Currency`, deliberately unmirrored).
- Owner questions Q1–Q8 in the feature spec.

# ADR-0037: Rooms are parts of `ServiceProvider` — an inner entity with a local id, stored as `jsonb` so the version guards them; equipment is free text; `Price` copied unmirrored

- **Status:** Accepted
- **Date:** 2026-12-09
- **Established by** the `directory-rooms-equipment` slice ([spec](../specs/directory-rooms-equipment/feature-spec.md)
  Q1–Q8; [plan](../specs/directory-rooms-equipment/technical-plan.md) D1–D12; owner approved
  2026-12-09 with the recommended defaults) — Phase 3 item 2.
- **Amends** ADR-0036 (D-13 covers rooms; D-14…D-18; three more write paths answer
  `OptimisticLockException`), ADR-0017 and ADR-0020 (cross-reference: the parts test's third run),
  ADR-0019 (a third `Currency`, unmirrored) — see the dated 2026-12-09 amendments at the foot of each.
  **ADR-0007 and ADR-0014 are applied, not amended:** `jsonb` through a custom `JsonbType`, the
  `OAuthIdentitySetType` precedent.

## Context

PRD US-3 asks for *"equipment lists, and room specs"* on a business profile; §7's story has a
musician comparing three rehearsal studios by their rooms and gear. `ServiceProvider` (ADR-0036)
exists, guarded by an optimistic `version` (D-13). Forces:

- **ADR-0017's test** — a part leaves its parent when it has its own references or an unbounded
  count. Options failed it (listings point at them; a Brand list is unbounded); attribute values
  passed it (ADR-0020) but live in their own table because **Search queries them by option id**.
- **A JS-free "edit room" form** must say *which* room across a request boundary.
- **The `version` guards only what Doctrine sees change.** A room-only save written beside the flush
  changes no mapped field.
- **Directory imports nothing from another context** (ADR-0036 D1), and rooms have an hourly rate.

## Decision

1. **Rooms are parts of `ServiceProvider`, not their own aggregate (D1).** The test run a third time:

   | | Rooms | Options (ADR-0017 → aggregate) | Attribute values (ADR-0020 → part) |
   |---|---|---|---|
   | Referenced from outside? | No | Yes — listings | No — Search reads rows, holds none |
   | Bounded count? | Yes — ≤ 20 | No | Yes |
   | Whose rules? | The place's | Partly the option's | The listing's |

   A future booking context would hold `(ServiceProviderId, RoomId)` — reaching the inner entity
   through its root — and its one rule on the place ("no remove with future bookings") would accrete
   in the remove handler (C-23's shape). Promotion is forced only if rooms are written often and
   independently (per-room calendars contending on one `version`).
2. **`Room` is an inner entity with a local identity, modelled immutably (D2).** `RoomId`
   (`UuidIdShape`, minted by `ServiceProviderRepository::nextRoomIdentity()`). The reason is the form,
   not a reference: a position ("room 2") silently means another room once a second tab removes
   room 1; with an id a stale edit is `RoomNotFound` (404). `Room` is `final readonly`; a revise
   replaces it with a new instance, same id, same position. Only the aggregate builds rooms from
   fields; `Room::reconstitute()` is `@internal` for the DBAL type.
3. **Storage: one `jsonb` column `rooms` on `directory_service_provider`, through `RoomListType`
   (D3).** The type is the **one encoder and one decoder** of the stored shape
   `[{"id","name","area","capacity","rate":{"amount","currency"}|null,"equipment"}]`; the keys are
   frozen. Decoding goes through every VO and fails loudly (`ValueNotConvertible`, D11) — a room is
   never silently dropped.
4. **The `version` covers rooms because the list is replaced, never mutated (D4, D-13 extended).**
   Every room write assigns a new `list<Room>`; Doctrine compares the old and new array by element
   identity, so the flush writes `rooms` and checks and bumps `version` in one `UPDATE`. A no-op
   (D-18) assigns nothing, so no `UPDATE` follows. Add/edit answer `OptimisticLockException` with a
   409 re-rendered from the submitted form; remove with a 303 + flash.
5. **Equipment is one free text per room (D5)** — `ProviderDescription`'s rule copied with a 2 000
   bound, rendered with escaped `nl2br`. Trigger to revisit: equipment becomes a facet.
6. **`Price` and `Currency` are copied into Directory, with no mirror test (D6).** File-for-file
   (integer minor units, string parsing, `USD|EUR|SEK`), one divergence: Directory's `InvalidPrice`
   messages echo no input. Search mirrors Listing's enum because it reads Listing's column; nothing
   reads Directory's rate, so the allow-lists are two owners' rules and may diverge.
7. **Invariants, continuing ADR-0036 (D7).**
   - **D-14** rooms are parts, reached only through the place; each has a `RoomId` unique within it.
   - **D-15** at most `MAX_ROOMS = 20`, decided on own state — no fact, no lock, **no overshoot**
     (two adds at 19 are two flushes of one row; the version refuses the second).
   - **D-16** room names unique within the place by `RoomName::key()`
     (`MB_CASE_LOWER_SIMPLE`); a revise excludes the room itself. No index, no lock.
   - **D-17** room writes are allowed in every status and change no status, `publishedAt` or place
     field; `publish()` stays gate-free.
   - **D-18** removing an absent room is a no-op.
   - **D-2** first in every room method. Order: add D-2 → D-15 → D-16; revise D-2 → `RoomNotFound`
     → D-16; remove D-2 → absent ⇒ return.
8. **UI: per-room JS-free pages under `/my-places/{id}/rooms` (D8)** in `PlaceRoomsController`;
   ADR-0036 D11/D12's rules (owner from the session, one 404 via `findOwned()` before the handler,
   CSRF before ownership on remove, GETs load no aggregate). The room list reads the **same**
   `findOwned()`/`findPublished()` row — one statement each.
9. **No event, no limiter, no new port (D9)**; lifecycle untouched (D10).
10. **Migration adds the column with `DEFAULT '[]'` and drops the default (D12)** — the mapping
    declares none, so `migration.make` stays empty.

## Alternatives

- **Rooms as their own aggregate.** Nothing references a room; the count is small; the rules are the
  place's. A second aggregate would need a lock or index for D-15/D-16 (C-17's cost). Rejected; the
  UUID ids keep promotion one migration away.
- **ADR-0020's storage** (unmapped table, repository delete-and-reinsert, `postLoad` hydration).
  Invisible to the `version`: a room-only save issues no `UPDATE`, so two tabs overwrite each other's
  rooms — ADR-0036 D10's bug again — unless a hand-written version bump goes beside every save; plus
  a listener, a `schema_filter` entry and a shape test, for indexes nothing reads. Rejected.
- **A Doctrine `<one-to-many>`.** `Collection` is a vendor import in the Domain; cascades decide
  transactions; the inverse side does not bump the owner's version. Rejected (ADR-0020's reasons).
- **Rooms addressed by position.** A stale tab edits the wrong room. Rejected (D2).
- **Equipment as a list of items, or through Catalog's schema.** A JS-free multi-input form, or a
  cross-context port and an ADR, for no search value today. Rejected (D5).
- **Import Listing's `Price`/`Currency`, or mirror them with a test.** Breaks ADR-0019 d.2; a mirror
  test binds two owners' allow-lists with no runtime coupling between them. Rejected (D6).

## Consequences

- **Easy:** the public page and every owner page stay one statement; D-15/D-16 need no lock or
  index; the version guards rooms with no new code.
- **Hard / to watch:**
  - **The `===` change detection is load-bearing.** A refactor that mutates the list in place (a
    `Rooms` collection with a mutable inner array) makes room writes invisible to Doctrine. AC-14 and
    mutation (i) guard it.
  - **Hydration is all-or-nothing.** Removing a currency from Directory's `Currency` or tightening a
    room rule is a data question first — run a row check, like `UAH`'s.
  - **Three `Currency` enums, two mirrored** (Listing ↔ Search); Directory's deliberately not.
  - A query on rooms across places ("under 20 €/h near me") would be unindexed `jsonb` — trigger to
    revisit storage: rooms become a facet.
  - Row size up to ~200 KB at the cap, TOASTed; the public page reads it whole.
  - Deploy: migrate before or with the code.

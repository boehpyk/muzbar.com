# Feature Spec: directory-rooms-equipment

> The *what & why*. Disposable: it dies once the feature ships and its behaviour lives in tests +
> code. Make it **executable** (measurable, enumerated), not pretty. Must not contradict the
> [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `directory-rooms-equipment`, Phase 3 item **2 of 11** — builds on
  `directory-provider-profile` (item 1); item 3 `directory-map` does not read rooms.
- **Bounded context(s):** **`Directory` only.** The `ServiceProvider` aggregate gains **parts**: a
  list of rooms, each with an equipment text. One new column on `directory_service_provider`
  (`rooms jsonb`), no new table. **No Listing, Catalog, Search, Identity or Notification change.**
- **Related PRD items:** US-3 (*"create a business profile with coordinates, **equipment lists, and
  room specs**"*), §7's story (*"three rehearsal studios … complete with their gear lists and room
  setups … booked a room externally"*), FR-4 (places on the map — not touched here).
- **Governing ADRs:** [ADR-0036](../../adr/0036-directory-context-service-provider-copied-lifecycle-geopoint-two-doubles-tick-guarded-by-version.md)
  (the aggregate, D-1…D-13, the `version` guard — **amended**: D-13 now covers rooms),
  [ADR-0017](../../adr/0017-attribute-schema-attributes-and-options-as-separate-aggregates.md) (the
  "parts or aggregate" test — **run a third time**, cross-reference amendment),
  [ADR-0020](../../adr/0020-attribute-values-parts-of-listing-validated-against-catalog-schema-guarded-by-refusal.md)
  (parts held immutably, written whole — **same model, different storage**, cross-reference amendment),
  [ADR-0014](../../adr/0014-google-sign-in-linked-identities-on-the-user-aggregate.md) (the
  `jsonb`-list-of-values-on-the-row precedent, `OAuthIdentitySetType`),
  [ADR-0019](../../adr/0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md)
  d.2/d.6/d.7 (`Price` in integer minor units; contexts copy, never import — **amended**: a third,
  unmirrored `Currency`), [ADR-0007](../../adr/0007-persistence-conventions-for-domain-aggregates.md)
  (`jsonb` via `JsonbType`, applied), and **ADR-0037** (new, task T0).
- **Status:** Approved 2026-12-09 — Q1–Q8 answered with the recommended defaults
- **Date:** 2026-12-09

> **What this slice teaches, beyond the feature.**
>
> 1. **ADR-0017's test, a third time, and a third storage.** Options left `Attribute` (referenced
>    from outside, unbounded); attribute values stayed in `Listing` but live in their own table
>    because Search queries them by option id. Rooms stay in `ServiceProvider` (nothing points at a
>    room, a place has a handful) **and** stay on the row as `jsonb`, because nothing outside the
>    place ever reads a room on its own. *The model decides "part or aggregate"; who else reads the
>    data decides the storage.*
> 2. **The repo's first inner entity with a local identity.** A room has a `RoomId` — not because
>    something outside points at it, but because a JS-free "edit room" form must say *which* room
>    across a request boundary, and a position ("room #2") silently means a different room after
>    another tab removes room #1. The id is local: nothing outside the place holds it.
> 3. **A set rule on parts needs no lock and no index.** C-17 (option labels unique) needed the tree
>    lock and a unique index because options are separate aggregates. D-16 (room names unique within
>    a place) is decided by the aggregate on its own state, and the existing `version` makes it hold
>    under two tabs — the consistency boundary *is* the guarantee. Likewise D-15's cap cannot
>    overshoot, unlike D-11's.
> 4. **A concurrency guard only guards what it can see.** ADR-0020's storage (an unmapped table
>    written beside the flush) would be invisible to Doctrine's `version`: a room-only save would
>    issue no `UPDATE`, bump nothing, and two tabs would silently overwrite each other's rooms. The
>    `jsonb` field is replaced on every room write, so the same flush that writes it checks and bumps
>    the version.

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Room** | A bookable space inside a place — "Live room", "Drum booth". A part of the place (`Room`, an inner entity), never reached except through it. | a place (the business); a listing |
| **Room id** (`RoomId`) | The room's identity **within its place**, minted once, never reused, never held outside the place. | a place id; a position in the list |
| **Size** | Floor area in **whole square metres**, 1–9 999, optional. | capacity |
| **Capacity** | How many people fit, 1–999, optional. | size |
| **Hourly rate** | What an hour in the room costs: a `Price` (integer minor units + `Currency`), optional — blank means "ask". | a listing's price (Listing's own `Price`; this is Directory's copy) |
| **Equipment** | Free text listing the gear in a room, one item per line by convention, 0–2 000 characters. Shown as written, never parsed, never searched. | Catalog attributes / a listing (gear for sale) |
| **Rooms section** | The list of rooms on the owner's edit page and on the public place page, in the order added. | — |

## User story

As a **studio or rehearsal-space owner**, I want **to describe each of my rooms — its name, size,
capacity, hourly rate and the gear in it — and keep that list current** so that **a musician can
tell from my place's page whether a room fits their band before contacting me**.

As a **musician**, I want **to see a published place's rooms with their size, capacity, rate and
equipment** on its page.

## In scope

- **Rooms section on `/my-places/{id}/edit`** (below the place form): every room in the order
  added — name, size, capacity, rate, the first line of equipment — each with **Edit** and
  **Remove**; an **Add a room** link; *"No rooms yet."* when empty. Available in every status
  (draft, published, withdrawn).
- **`/my-places/{id}/rooms/new`** (GET form, POST add): name, size (m²), capacity, hourly rate
  (amount + currency select, default `EUR`), equipment (textarea). **Save** → 303 to the edit page's
  rooms section (`#rooms`), flash *"Room added."*
- **`/my-places/{id}/rooms/{roomId}/edit`** (GET prefilled, POST revise) — the same form, **Save** →
  303 `#rooms`, flash *"Room saved."*; the room keeps its position.
- **`POST /my-places/{id}/rooms/{roomId}/remove`** — CSRF first, then ownership; 303 `#rooms`,
  flash *"Room removed."*; removing an already-removed room is the same success (no write).
- **Public `/places/{id}`**: a **Rooms** section when the place has rooms — per room the name
  (`<h3>`), a spec line (*"25 m² · up to 5 people · 250.00 SEK / hour"*, omitting what is blank),
  and the equipment with line breaks kept (escaped). No section when there are none.
- **Caps:** at most **20** rooms per place; equipment at most 2 000 characters.
- Directory's own copies of **`Price`** and **`Currency`** (`USD`, `EUR`, `SEK`).

## Non-goals (explicit, hold the line)

- **No booking, availability, calendar or opening hours.** (A future booking context would refer to
  a room as `(ServiceProviderId, RoomId)` — plan D1; nothing for it is scaffolded.)
- **No structured equipment**: no Catalog crossing, no list-of-items model, no equipment facet or
  search, no "has a drum kit" filter on the map (plan D5; trigger: equipment becomes a facet).
- **No room photos**, no room description beyond equipment, no per-room contact.
- **No reordering** of rooms (order added); no bulk edit; no room count or rate on "Your places"
  or on the map (item 3 reads the place only).
- **No rates other than hourly** (day rates, packages, "from" prices — write them in equipment or the
  place description). No cross-currency anything.
- **No room-level publish/withdraw** — a room is public exactly when its place is.
- **No rule tying rooms to the place's kind** (Q7) and **no publish gate** — a place with zero rooms
  (a shop) publishes as before.
- **No domain event, no rate limiter, no new port** (one method on the existing repository port).
- **No new table, no erasure-list change** — rooms live in the already-listed row.

## Acceptance criteria (the Definition of Done checklist)

Fixture: **Ann** and **Bob**, verified members; Ann owns one place, **Sound Garage** (a draft unless
stated), no rooms. A **valid room input** is: name `Live room`, size `25`, capacity `5`, rate
`250` `SEK`, equipment `Yamaha Stage Custom kit\nAmpeg SVT bass rig\n2× Marshall JCM800`.

### Value objects (Domain unit, no kernel)

- [ ] **AC-1 (`RoomName`)** — 1–60 characters after `trim(' ')` (`mb_strlen`: 60 Cyrillic letters
      accepted, 61 refused; `A` accepted); refuses blank, any `\p{Cc}` (incl. `\t`, `\n`, `\0`) and
      invalid UTF-8; `"Live room\0"` is **refused, not trimmed**. `key()` is
      `mb_convert_case(…, MB_CASE_LOWER_SIMPLE)` — `"LIVE Room"` and `"live room"` share a key; a
      60-char name containing `İ` yields a 60-char key. Fixed messages, no input echoed.
- [ ] **AC-2 (`RoomArea`, `RoomCapacity`)** — `RoomArea::fromInput()` accepts `1`, `25`, `9999`,
      `" 25 "` (ASCII spaces trimmed), `007` (→ 7); refuses `0`, `10000`, `12.5`, `12,5`, `1e3`,
      `0x10`, `-5`, `+5`, `٢٥` (non-ASCII digits), `"25\0"`, `"25\n"`, `abc`.
      `RoomCapacity::fromInput()` the same shape over 1–999 (`1000` refused). Both expose `toInt()`.
- [ ] **AC-3 (`RoomEquipment`)** — 0–2 000 characters after `trim(" \t\n\r")`; `\t\n\r` allowed
      inside; any other `\p{Cc}` (`\0`, `\x1B`) and invalid UTF-8 (`"ab\xC3"`) refused; empty is `""`.
      2 000 emoji accepted, 2 001 refused.
- [ ] **AC-4 (`Price`/`Currency` copy)** — Directory's `Price` accepts and refuses **exactly**
      listing-draft's `Price` lists (copied as data), including `1.15` → 115 and `0.29` → 29 minor
      units (no float), `1234,50` → 123450; `Currency` has exactly `USD`, `EUR`, `SEK`, each with 2
      minor units. **Unlike Listing's, no message echoes the input.** `PriceTest`'s `float` source scan
      is copied for Directory's file.
- [ ] **AC-5 (`RoomId`)** — `UuidIdShape` with its own `InvalidRoomId`; added to `UuidIdShapeTest`'s
      ring (`RoomId::equals(ServiceProviderId)` is a `TypeError`).

### Aggregate (Domain unit)

- [ ] **AC-6 (add, D-14)** — `addRoom($ann, $id, name, size?, capacity?, rate?, equipment)` appends a
      room with exactly those values; `rooms()` returns them in the order added; size, capacity and
      rate may each be null. Works on a draft, a published and a withdrawn place; never changes
      `status`, `publishedAt` or any place field (D-17).
- [ ] **AC-7 (cap, D-15)** — with 19 rooms an add succeeds; with 20 it throws `TooManyRooms`
      (`MAX_ROOMS = 20`) and the list is unchanged.
- [ ] **AC-8 (names unique, D-16)** — adding `live ROOM` beside `Live room` throws `RoomNameTaken`;
      revising room B to `LIVE ROOM` throws it; revising `Live room` to `Live Room` (itself) succeeds.
      D-15 is checked **before** D-16 (at 20 rooms with a duplicate name: `TooManyRooms`).
- [ ] **AC-9 (revise)** — `reviseRoom($ann, $id, …)` replaces every field of that room at once (a null
      size/capacity/rate clears it), **keeps its id and its position**, leaves other rooms untouched;
      an unknown `RoomId` throws `RoomNotFound`.
- [ ] **AC-10 (remove, D-18)** — `removeRoom($ann, $id)` removes it, the others keep their order;
      removing an id not in the list is a **no-op**: `rooms()` is identical
      (`assertSame`) before and after, so Doctrine sees no change and no `UPDATE` follows (AC-14).
- [ ] **AC-11 (ownership, D-2)** — `addRoom`/`reviseRoom`/`removeRoom` by Bob throw `NotTheOwner`
      **before anything else** (Bob's revise of an unknown room id is `NotTheOwner`, not
      `RoomNotFound`; Bob's add at 20 rooms is `NotTheOwner`, not `TooManyRooms`), and change nothing.
- [ ] **AC-12 (refusal assigns nothing)** — every refusal in AC-7…AC-11 leaves `rooms()` identical
      (`assertSame`) to before the call.

### Persistence (real DB, DAMA)

- [ ] **AC-13 (round trip + stored shape)** — a place with two rooms (one with every field, one with
      only a name) saved, then loaded through a **fresh** EntityManager, has equal rooms in the same
      order with equal `Price`s. The raw `rooms` column, decoded, `assertEquals` (not `assertSame` —
      `jsonb` reorders keys) the literal
      `[{"id":…,"name":"Live room","area":25,"capacity":5,"rate":{"amount":25000,"currency":"SEK"},"equipment":"Yamaha…"},{"id":…,"name":"Booth","area":null,"capacity":null,"rate":null,"equipment":""}]`.
      `information_schema` says `rooms` is `jsonb`, `NOT NULL`, no default.
- [ ] **AC-14 (version sees rooms, D-13)** — an add, a revise and a remove of a room each raise the
      row's `version` by exactly 1; a no-op remove (absent id) issues **no** `UPDATE`
      (`QueryRecordingStatement`) and leaves `version` unchanged.
- [ ] **AC-15 (hydration is loud)** — a row whose `rooms` holds an unknown currency (`"UAH"`), an
      unknown key shape, or a name of 61 characters fails to hydrate with a DBAL conversion exception
      naming the type — a room is never silently dropped.
- [ ] **AC-16 (migration)** — existing rows get `rooms = '[]'` and still load (zero rooms); a second
      `make migration.make` after T7 is empty.

### Application / Feature (real DB, DAMA)

- [ ] **AC-17 (add)** — Ann `POST /my-places/{id}/rooms/new` with the valid input → 303 to
      `/my-places/{id}/edit#rooms`, flash *"Room added."*; the row's `rooms` holds one room with
      `area 25, capacity 5, rate {25000, SEK}`, the equipment as typed, and a UUIDv7 `id`. Blank size,
      capacity and amount store `null` (never `0`); a blank amount ignores the currency.
- [ ] **AC-18 (edit, remove)** — the edit GET is prefilled from the stored room (rate `250.00`, `SEK`);
      saving a new name → 303, flash *"Room saved."*, same `id`, same position; Remove (valid CSRF) →
      303, flash *"Room removed."*, the room gone; a second, sequential Remove of the same id → 303,
      the same flash, nothing written.
- [ ] **AC-19 (refusals re-render)** — each refusal in the failure contract → **422**, the form
      re-rendered with Ann's input intact and the error on the named field (root for the cap), **the row
      byte-identical** (`rooms` and `version`). The **raw strings** reach the VOs: size `12.5` and
      `1e3` are refused with `RoomArea`'s message, not a form-type message (no numeric transformer).
- [ ] **AC-20 (cap, D-15, HTTP)** — at 20 rooms the add page's POST → 422, root error *"This place
      already has 20 rooms — the most one place can hold."*; still 20.
- [ ] **AC-21 (only the owner — one 404)** — Bob's `GET`/`POST` of `rooms/new` and `rooms/{rid}/edit`
      on Ann's place, and `POST rooms/{rid}/remove` with a valid CSRF token minted for Bob → **404**,
      identical (after the established normalisation) to the 404 for an unknown place id, a malformed
      place id, an unknown room id and a malformed room id; Ann's row byte-identical. Bob's
      **invalid** input on Ann's place is a 404, not a 422 (`findOwned()` before the handler).
- [ ] **AC-22 (anonymous, CSRF)** — anonymous requests to every room route → `/login` entry point,
      nothing written. Add/edit with a bad form token → 422 CSRF error; remove with a bad token →
      **403, checked before ownership** (Bob's place and Ann's give the same 403).
- [ ] **AC-23 (two tabs, D-13 — the reason for the storage)** — driven at the handler level with two
      EntityManagers that both load before either saves: (i) A adds `Live room`, B adds `Drum booth` →
      B throws `OptimisticLockException`; the row's rooms are exactly `[Live room]` (B did **not**
      overwrite A's add, and B's room is not there); (ii) A revises the place's name, B adds a room →
      B refused, A's name stands; (iii) A and B both remove the same room → B refused. Plus HTTP:
      a raced add/edit → **409** with the submitted input and root error *"This place was changed in
      another window. Reload the page and save again."*; a raced remove → 303 with flash *"This place
      was changed at the same moment. Check the rooms below and remove again if you still want to."*
      A save on a fresh load after the race succeeds.
- [ ] **AC-24 (GETs write nothing, budgets)** — the room new/edit GETs, the place edit GET and
      `/places/{id}` issue no `INSERT`/`UPDATE`/`DELETE`. Statement budgets (user refresh excluded):
      `/my-places/{id}/edit` **1** (rooms come in the same `findOwned()` row), `rooms/new` GET **1**,
      `rooms/{rid}/edit` GET **1**.
- [ ] **AC-25 (room id from the route only)** — a POST body carrying `id`/`room_id` of another room
      changes nothing about which room is revised; extra fields are ignored, not a 422.

### Public page

- [ ] **AC-26 (shown)** — anonymous `GET /places/{id}` of Ann's **published** place with the valid
      room and a name-only `Booth` → 200; a `section.place-rooms` with `<h3>Live room</h3>`, the line
      *"25 m² · up to 5 people · 250.00 SEK / hour"*, the three equipment lines separated by `<br>`,
      then `<h3>Booth</h3>` with **no** spec line and no empty labels — in that order. A place with no
      rooms renders no `place-rooms` section. Equipment `<script>alert(1)</script>` renders escaped.
- [ ] **AC-27 (budget, D-10 unchanged)** — the public page is **exactly 1** statement (rooms in the
      same `findPublished()` row); no statement names `owner_id` or selects `*`; draft, withdrawn,
      unknown and malformed still give the **one** 404, rooms or not.
- [ ] **AC-28 (edits show at once)** — after Ann revises or removes a room of her published place,
      the next public GET shows the change.

### Cross-cutting

- [ ] **AC-29 (isolation)** — `DirectoryIsolationTest` stays green and now covers the new files:
      Directory's `Price`/`Currency` are its own (no `App\Domain\Listing` anywhere under
      `Domain|Application/Directory`); the `|raw` scan over `templates/directory/` stays green.
      `CurrencyMirrorTest` is unchanged (Search ↔ Listing only — plan D6).
- [ ] **AC-30 (silence)** — every refusal above is a 4xx, never logged at `error` (except the
      bad-CSRF remove's framework `request.ERROR`, ADR-0036 AC-27's exception); `RecordingSentryTransport`
      stays empty.
- [ ] **AC-31 (tests bite)** — each mutation fails a named test (recorded in the commit message):
      - (a) drop D-2 in `addRoom`/`reviseRoom`/`removeRoom` → AC-11 / AC-21
      - (b) D-2 checked after `RoomNotFound` or after D-15 → AC-11
      - (c) D-15 as `>` instead of `>=` → AC-7 / AC-20
      - (d) D-16 compares names case-sensitively (`toString()` instead of `key()`) → AC-8
      - (e) D-16 does not exclude the room being revised → AC-8 (rename to itself)
      - (f) `reviseRoom` appends the revised room instead of replacing it in place → AC-9 / AC-18
      - (g) `removeRoom` of an absent id throws → AC-10 / AC-18
      - (h) `reviseRoom` keeps the old room's fields for a blank size/capacity/rate instead of
        clearing them → AC-9
      - (i) rooms written by a separate DBAL `UPDATE`/table beside the flush (version blind) →
        AC-14 / AC-23
      - (j) `version` removed from the mapping → AC-23
      - (k) `RoomArea`/`RoomCapacity` parsed with `is_numeric()`/`(int)` → AC-2 (`1e3`, `0x10`, `12.5`)
      - (l) `RoomEquipment` or `RoomName` with PHP's default `trim()` → AC-1 / AC-3 (`\0` laundered)
      - (m) Directory's `Price` parses through a float → AC-4 (`1.15`)
      - (n) a `Domain/Directory` file imports Listing's `Price` or `Currency` → AC-29
      - (o) blank size/capacity stored as `0`, or a blank amount still builds a `Price` → AC-17
      - (p) `RoomListType` drops a bad stored room instead of throwing → AC-15
      - (q) a room route answers Bob with 403 instead of 404 → AC-21
      - (r) the remove route checks ownership before CSRF → AC-22
      - (s) the room POST skips `findOwned()` before the handler → AC-21 (Bob's invalid input → 422)
      - (t) rooms read by a second statement on the public page or the edit GET → AC-24 / AC-27
      - (u) `rooms` selected without the `status = 'published'` row filter (e.g. a separate rooms
        read by place id) → AC-27
      - (v) equipment rendered with `|raw` or without `nl2br` → AC-26 / AC-29
      - (w) the room id taken from the POST body → AC-25
- [ ] **AC-32** — `make check` green, `make test` passes **twice in a row**, Deptrac 0 violations with
      `--fail-on-uncovered`, `make migration.make` empty after T7, CI-mode run
      (`php -d zend.assertions=-1 vendor/bin/phpunit`) green.

---

## Failure contract

| Condition | Expected behaviour | Kind |
|---|---|---|
| Room name blank / too long / control chars / invalid UTF-8 | `InvalidRoomName` → 422 on `name`: *"Enter a room name of 1–60 characters."* / *"The room name contains characters that aren't allowed."* | user error |
| Size not a whole number 1–9 999 | `InvalidRoomArea` → 422 on `area`: *"Enter the size in whole square metres, from 1 to 9999."* | user error |
| Capacity not a whole number 1–999 | `InvalidRoomCapacity` → 422 on `capacity`: *"Enter how many people fit, from 1 to 999."* | user error |
| Rate malformed / out of range | Directory's `InvalidPrice` → 422 on `rate`: *"Enter the hourly rate as a number, e.g. 250 or 250.50."* / *"Enter an hourly rate between 0.01 and 9,999,999.99."* (no input echoed) | user error |
| Currency not in the list (tampered select) | The `ChoiceType` refuses first → 422 on `currency`: *"Choose USD, EUR or SEK."* (the handler's `InvalidPrice::unsupportedCurrency()` maps to the same text) | tampering |
| Rate blank, currency anything | No rate stored; the currency is ignored (not validated) | by design |
| Equipment too long / control chars | `InvalidRoomEquipment` → 422 on `equipment`: *"Keep the equipment list under 2,000 characters."* / *"The equipment list contains characters that aren't allowed."* | user error |
| Duplicate room name in the place | `RoomNameTaken` → 422 on `name`: *"This place already has a room with that name."* | user error |
| 21st room | `TooManyRooms` → 422 root: *"This place already has 20 rooms — the most one place can hold."* | limit |
| Several errors at once | Parsed in form order (name, size, capacity, currency, rate, equipment), then D-15, then D-16; the **first** refusal is reported | by design |
| Someone else's / unknown / malformed place id, or unknown / malformed room id, on any room route | 404, identical for all; never 403 | authz |
| Edit a room another tab removed | `RoomNotFound` → the same 404 | stale tab |
| Remove a room already removed (sequential) | No-op, 303, *"Room removed."* | by design |
| Two room writes (or a room write and a place write) loaded before either saved | Second save fails the version check: add/edit → **409** re-rendered from the submitted input; remove → 303 + flash (ADR-0036 consequence: every write path answers `OptimisticLockException`) | concurrency |
| Bad CSRF on add/edit | 422, form CSRF error | tampering |
| Bad CSRF on remove | 403 before ownership | tampering |
| Anonymous on any room route | Entry point → `/login`, target stashed (ADR-0015) | authz |
| A stored room no longer valid (a currency removed from `Currency`, a tightened bound) | The place fails to hydrate — public page and owner pages 500, loudly (AC-15). Removing a currency or tightening a room rule is a **data question first**: run a row check, like `UAH`'s | deploy |
| Deploy window: code before migration | Every Directory page 500s (the reads name `rooms`) until `migrate` (seconds). **Migrate before or with the code.** | deploy |
| Deploy window: migration before code | An old-code create in that window fails `NOT NULL` on `rooms` (500) — seconds; accepted (plan D12) | deploy |
| Postgres down | The usual 500 | dependency |

---

## Questions for the owner

Each has a recommended default; the plan is written to the default. Answer at the approval gate.

- **Q1 — Rooms: parts of the place, or their own aggregate?** **Recommend: parts** (plan D1).
  ADR-0017's test: a part leaves when it has its own references or an unbounded count. Nothing
  points at a room today; a place has a handful (capped at 20). **Would a future booking feature
  change that?** No: a booking would hold `(ServiceProviderId, RoomId)` and own its own rules
  (overlaps, availability); the only rule it adds to the place is "a room with future bookings
  cannot be removed" — a guard that accretes in the remove handler, C-23's shape. Promotion would be
  forced only if rooms were written often and independently (per-room calendars contending on the
  place's `version`). If that day comes, the `RoomId`s are already UUIDs, so moving `jsonb` into a
  table is one migration with stable ids.
- **Q2 — Storage: `jsonb` on the place row, or ADR-0020's separate table?** **Recommend: `jsonb`**
  (`rooms`, one custom `JsonbType`, the `OAuthIdentitySetType` precedent — plan D3). The table
  would need a listener, a `schema_filter` entry, a shape test, and — the decisive point — it would
  be invisible to the `version` guard, so two tabs would silently overwrite each other's rooms
  unless a hand-written version bump is added. `jsonb` costs nothing a room needs: nothing searches
  rooms, and the public page stays one statement. **Ceiling:** "rooms under 20 €/h near me" would
  query `jsonb` unindexed — trigger to revisit: rooms become a search facet.
- **Q3 — Equipment: free text per room, a list of items, or Catalog's schema?** **Recommend: one free
  text per room** (0–2 000 chars, one item per line by convention, shown with line breaks). A list of
  strings buys nothing until equipment is searched, and needs a JS-free multi-input form; a Catalog
  crossing is a big ADR for no search value today. Place-wide gear goes in the place description.
  Trigger to revisit: equipment becomes a facet.
- **Q4 — Which room fields are required?** **Recommend: name only.** Size, capacity and hourly rate
  are optional — many studios quote "on request". The public spec line omits what is blank.
- **Q5 — Caps.** **Recommend: 20 rooms per place, 2 000 characters of equipment per room, names
  1–60.** Enough for a large rehearsal complex; bounds the row at ~200 KB worst case.
- **Q6 — Currencies.** **Recommend: Directory's own `Currency` copy with `USD`, `EUR`, `SEK` (the same
  list as Listing today), and no mirror test** — Search mirrors Listing because Search reads
  Listing's column; nobody reads Directory's, so the two lists may diverge on purpose (e.g. adding
  `NOK` for studios only). The CLAUDE.md "add a currency to both" footgun gains a line: *two of the
  three enums are mirrored, the third is not*.
- **Q7 — Rooms for every kind, shops included?** **Recommend: yes, no rule** — a shop may have a
  demo or repair room; a rule would refuse something harmless and add a kind change edge case
  (a studio with rooms changed to a shop).
- **Q8 — Rate per hour only?** **Recommend: yes** (the roadmap's wording). Day rates and packages go
  in the equipment text or the place description until someone asks.

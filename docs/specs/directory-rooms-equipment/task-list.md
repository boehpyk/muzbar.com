# Task List: directory-rooms-equipment

> Ordered, small tasks in DDD canonical order. Each should be reviewable in < 5 minutes and is one
> commit on `feature/directory-rooms-equipment`. Run `make check` before each commit. Check off as
> you go.

**Status:** Approved 2026-12-09 (Q1–Q8: recommended defaults).

**Rules for the whole slice:**
- Nothing under `Domain/Directory` or `Application/Directory` references another context. **Copy**
  `Price`/`Currency`; never import Listing's. No mirror test for the copy (plan D6).
- **Rooms are replaced, never mutated** — every room write assigns a new `list<Room>`, so the flush
  writes `rooms` and checks/bumps `version` (plan D4). Never move rooms to a separate table or a DBAL
  write beside the flush without re-solving D-13.
- `RoomListType` is the **one** encoder and decoder of the stored shape; hydration fails loudly.
- D-2 first in every room method; someone else's / unknown / malformed is one 404, never 403;
  `findOwned()` before the handler; remove checks CSRF before ownership; GETs load no aggregate.
- `trim($x, <explicit list>)`, never PHP's default; regexes `/D`; digit whitelists without `/u`;
  `trim: false` on every form text field; no VO message echoes input.

## Decisions & prerequisites
- [x] **T0:** `/adr` → **ADR-0037** (plan D1–D12, the three-way storage table, alternatives incl.
      own aggregate / ADR-0020 table / Doctrine collection / list-of-items equipment / Catalog
      crossing / mirrored currency; consequences) + dated amendments: ADR-0036 (D-13 covers rooms,
      D-14…D-18, three more write paths answer `OptimisticLockException`), ADR-0017 and ADR-0020
      (cross-reference: the parts test's third run, storage chosen by who reads), ADR-0019 (a third
      `Currency`, unmirrored). No code.

## Domain — `Directory`
- [x] **T1:** `RoomId` (`UuidIdShape` + `InvalidRoomId`).
- [x] **T2:** `RoomName` (+ `key()`, simple lower-case fold), `RoomArea`, `RoomCapacity`,
      `RoomEquipment` + their exceptions (fixed messages, explicit trims, `MAX_*` constants).
- [ ] **T3:** Copy `Price`, `Currency`, `InvalidPrice` into `Domain/Directory` (docblocks name the
      twin; fixed messages — the one divergence).
- [ ] **T4:** `Room` inner entity (`final readonly`, `@internal reconstitute()`); `ServiceProvider`
      gains `$rooms`, `MAX_ROOMS`, `addRoom()`/`reviseRoom()`/`removeRoom()`/`rooms()` in D7's order,
      docblock D-14…D-18 + the replace-never-mutate note; `TooManyRooms`, `RoomNameTaken`,
      `RoomNotFound`.
- [ ] **T5:** `ServiceProviderRepository::nextRoomIdentity()`.

## Application
- [ ] **T6:** `AddRoom`/`ReviseRoom`/`RemoveRoom` (no defaults) + handlers (parse in form order,
      blank → null, blank amount ignores currency, malformed room id → `RoomNotFound`, D4 comment at
      the save).

## Infrastructure
- [ ] **T7:** `RoomListType` (`directory_room_list`) + `doctrine.yaml` type + mapping field +
      `nextRoomIdentity()` in the adapter; `make migration.make`, then hand-edit to D12 (add with
      `DEFAULT '[]'`, drop the default); migrate dev + test; a second `migration.make` is empty.
- [ ] **T8:** `DbalPlaces`: `rooms` in `findPublished()` and `findOwned()`'s existing statement,
      decoded through the type; `@phpstan-type`s updated.
- [ ] **T9:** `RoomFormType` (`TextType` size/capacity/amount, `ChoiceType` currency default `EUR`,
      textarea equipment, `trim: false`, `allow_extra_fields`, no constraints).
- [ ] **T10:** `PlaceRoomsController` (new / edit / remove — refusal mapping, 404s, CSRF-first remove,
      409 and race flash) + `directory/room_form.html.twig` + the `#rooms` section on
      `directory/form.html.twig` (edit page only).
- [ ] **T11:** `place-rooms` section in `directory/show.html.twig` (spec line omitting blanks, escaped
      `nl2br` equipment) + `_directory.scss`.

## Tests (qa)
- [ ] **T12:** Domain unit — the four room VO tests, Directory `PriceTest`/`CurrencyTest` (Listing's
      lists as data + `float` scan), `ServiceProviderRoomsTest` (AC-1…AC-12); `UuidIdShapeTest` ring.
- [ ] **T13:** Persistence — round trip on a fresh EM, stored-shape literal, `information_schema`,
      version +1 per write, no-op no `UPDATE`, loud hydration, migrated-row load (AC-13…AC-16).
- [ ] **T14:** `PlaceRoomsTest` (AC-17…AC-25, AC-30; AC-23's two-EntityManager races + HTTP 409 and
      race flash); `DirectoryFactory` gains a `withRooms()` that goes through `addRoom()` and saves
      through the repository.
- [ ] **T15:** `PublicPlaceTest` additions (AC-26…AC-28: section markup and order, exactly 1
      statement, no `owner_id`, one 404 unchanged); AC-29's isolation and `|raw` scans still green.
- [ ] **T16:** Mutations (a)–(w) from AC-31, each run and recorded in the commit message.

## Docs
- [ ] **T17:** `CLAUDE.md` status entry + Directory footgun lines (*rooms are replaced, never
      mutated — the version sees them only that way; `RoomListType` is the one encoder, its keys are
      frozen; hydration is loud — a currency removal or room-rule tightening is a data question;
      three `Currency` enums, two mirrored, Directory's deliberately not*); `docs/roadmap.md` item 2
      ticked with a one-line summary; `docs/infrastructure.md` deploy note (migrate before or with the
      code); `FORboehpyk.md` chapter (*the parts test a third time; why the same model got a third
      storage; a local id for a form, not for a reference; a set rule with no lock*).

## Verify
- [ ] **T18:** `/verify` → reviewer PASS, AC-1…AC-32 checked, `make test` twice, CI-mode run green.

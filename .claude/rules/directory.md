---
paths:
  - "src/src/*/Directory/**"
  - "src/templates/directory/**"
  - "src/tests/**/Directory/**"
---

# Directory: places and rooms

**Directory** ([ADR-0036](../../docs/adr/0036-directory-context-service-provider-copied-lifecycle-geopoint-two-doubles-tick-guarded-by-version.md)):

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

**Place photos** (ADR-0036/0047 amendments of 2026-12-26; files: [media](./media.md)):

- **The `version` guards them, not a row lock** (D-26…D-29). Listing's twin locks, because it has no `version`. Do not align them.
- **Load the place after `keep()`, never before**: decoding takes over a second, and any save between a load and its save is a
  conflict. Loading first refuses somebody for every edit made during an upload.
- **`OptimisticLockException` does not prove that nothing was committed**: Doctrine throws it for a failed `COMMIT` too. So a
  conflict on add keeps its files for the sweep; only a `\DomainException` discards them.
- **`$photos` is replaced, never mutated, and a change of nothing must assign the same object** (`Photos::withCover()` returns
  `$this`): a new object bumps `version` and refuses somebody else's save.
- **Photos are allowed in every status, taken down included**, and a photo write moves nothing else, `publishedAt` least of all.
- **The edit page has two forms**: select `form[name="service_provider_form"]`, never the first `form`.
- **`photos`' JSON keys are frozen**: the sweep's SQL names `key`. One malformed photo fails all of `/places`.

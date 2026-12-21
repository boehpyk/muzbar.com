# Technical Plan: admin-moderation

> The *how*. Disposable. Approved with the feature-spec before any code. DDD canonical order.
> New ADR: **ADR-0042 — moderation: a role's act beside ownership's, a `TakenDown` state, and a
> moderator never makes anything public** (next free number; verified: 0041 is the last).
> Amendments: ADR-0005 (role permission for moderation acts), ADR-0019 (an admin write of a `Listing`
> is a claim), ADR-0021 + ADR-0036 (each lifecycle gains a state — still copied, not shared),
> ADR-0006 (two `@source` lines), ADR-0031 (L-30 unchanged; noted).

## Decisions (each goes into ADR-0042 unless marked)

**D1 — A moderator's act is its own named method with no owner check; the role is checked at the
door.** `Listing::takeDown()` / `reinstate()` and `ServiceProvider::takeDown()` / `reinstate()` take no
`SellerId`/`OwnerId`. Ownership (L-6, D-2) is a **fact about the aggregate**, so the aggregate checks it;
"is this person an admin" is a fact about the **session**, so the boundary checks it (two locks,
ADR-0005). Rejected: an `Actor` VO (`Seller | Moderator`) passed to `withdraw()` — it would put Identity's
role vocabulary into Listing and Directory (two local copies of "moderator"), turn every existing
`withdraw()` call site into a branch, and blur the one thing worth teaching here: *relationship
permission lives in the model, role permission lives at the edge*. Rejected: reusing `withdraw()` with
the owner's id read from the row — a lie in the code ("the owner withdrew it") and it would make
moderation undoable by the owner.

**D2 — `TakenDown` is a fourth status, and the owner cannot leave it.** Weighed against the smallest
model (an admin withdraw = plain `Withdrawn`): that is one click for the owner to undo, so it is not
moderation, only a suggestion — honest only if the owner accepts "moderation is advisory until a ban
exists" (Q1 offers it). A flag beside `Withdrawn` (`withdrawn_by_moderator`) was rejected: a state
spread over two columns, readable only together, is a status that pretends not to be one. The status
column is `varchar(16)`; `taken_down` fits, no DDL for it.
- `Listing`: **L-36** take-down — `Draft` refused (`ListingNotPublished::cannotTakeDown()`, never
  public), `TakenDown` no-op (returns `false`), `Published` (live **or expired**) / `Withdrawn` →
  `TakenDown`, `takenDownAt = $now`. **L-37** a taken-down listing is never made public by its
  seller: `publish()` refuses (`ListingTakenDown`, after L-6), `withdraw()` is a **no-op** (must not
  launder it into `Withdrawn`), `renew()` already refuses (not `Published`). `revise()` is allowed and
  leaves the status (L-13 does not bite — not published). **L-38** reinstate — `TakenDown →
  Withdrawn`, anything else a no-op (`false`); `takenDownAt` kept.
- `ServiceProvider`: **D-23 / D-24 / D-25**, the same three rules, copied (exceptions
  `ServiceProviderNotPublished::cannotTakeDown()`, `ServiceProviderTakenDown`). D-17 extends: room
  writes stay allowed in every status, `TakenDown` included. D-11 counts `TakenDown` (every status).
- Both `takeDown()`/`reinstate()` return `bool` (changed or not) — `remindToRenew()`'s shape — so the
  handler writes nothing on a no-op.

**D3 — A moderator never makes anything public.** Reinstate goes to `Withdrawn`, not `Published`:
publishing a listing runs a gate (L-2, L-9, L-13) against today's schema and starts a new 30-day life
(L-29); both are the seller's decisions, and an admin-published listing would also fire
`ListingPublished` → alert mail on the seller's behalf. One rule, both contexts, no exception.

**D4 — Audit trail: *when* only (`taken_down_at`), kept after reinstate.** Null exactly when never taken
down; set by `takeDown()` only. Who: there is one admin, so "who" is always the owner; storing it costs
a `ModeratorId` VO + DBAL type per context and puts an admin's id on rows erasure must then reason about.
`ponytail:` add `taken_down_by` **before a second `ROLE_ADMIN` is granted** — recorded in ADR-0042 and
beside `grant-role` in the runbook (admins stay console-minted, `admin-users` D3). Q2.

**D5 — No domain event, no owner mail** (ADR-0008: an event waits for its first listener). The seller
sees "Taken down by a moderator" on their own page. Follow-up `moderation-notice` (Q3).

**D6 — The listing write is a claim, never `save()`** (ADR-0032's shape, ADR-0019 amendment: *a write
of a `Listing` by anyone but its seller loads it without excluding the seller*). `save()` deletes and
re-inserts every attribute value from the loaded copy, so a seller's Details edit committed between
the admin's load and write would be silently reverted. New port method
`ListingRepository::saveModeration(Listing $listing, ListingStatus $from): bool` —
`UPDATE listing_listing SET status = :status, taken_down_at = :at WHERE id = :id AND status = :from`,
`rowCount() === 1`, then detach. Inside `holdSteady()` (ADR-0019 d.5: every Listing write).
`ponytail:` **known ceiling** — the opposite race: a *seller's* `withdraw()`/`publish()` loaded
before the take-down and flushed after it writes its own status over `taken_down` (Listing has no
`version`). Window = one request; the admin list shows the result; the fix is a `version` on
`listing_listing` (ADR-0036 d.10's shape) when it matters. Recorded in ADR-0042.

**D7 — The place write is an ordinary flush under the `version`** (ADR-0036 d.10). The seller race of D6
does not exist here — either flush is refused. Every write path answers `OptimisticLockException`
(the ADR-0036 footgun): the admin controller's answer is a 303 + flash (AC-13).

**D8 — Admin reads are new methods on each context's own read model, may select `owner_id` /
`seller_id`, and show ids only.** `DbalPlaces::forAdmin()` / `findForAdmin()`;
`DbalAdminListings` (new — `DbalSellerDrafts` is a seller's read model; its name would lie). Emails
stay in Identity: `admin-users` turns the ids into links to `/admin/users/{id}` (a template must not
reference a route that does not exist yet). The admin place page applies the **public consent rule**
to handles (`CASE WHEN phone_shown THEN phone END`): moderation judges what is or was public; an
unticked handle is the owner's private data even from the admin (AC-12).

**D9 — No `MAX_PAGE` clamp on admin lists** (the public clamp protects the box from strangers; the admin
is trusted). `page` 1…10 000, else 1. No index: `id DESC` is the pkey; filters on a few thousand rows
are seq scans (`ponytail:` an `(owner_id)`/`(seller_id)` index when the lists slow down).

## Domain layer (pure PHP)

- **`Listing`** (`Domain/Listing/Entity/Listing.php`): `private ?\DateTimeImmutable $takenDownAt = null`
  (declared outside the constructor, like the location — hydrated objects always initialised);
  `takeDown(\DateTimeImmutable $now): bool` (L-36), `reinstate(): bool` (L-38), `takenDownAt()`;
  `publish()` gains L-37 after L-6; `withdraw()` gains the `TakenDown` early return. Class docblock: the
  lifecycle paragraph becomes `Draft → Published ⇄ Withdrawn`, `Published|Withdrawn → TakenDown →
  Withdrawn`, plus "a moderator never makes anything public".
- **`ListingStatus`**: `case TakenDown = 'taken_down';` + `label(): string` (UI word; "Taken down by a
  moderator"). Search's SQL reads `'published'` only — no mirror to update.
- **`ServiceProvider`** / **`ProviderStatus`**: the same, D-23…D-25; `ProviderStatus::label()`.
- **Exceptions:** `ListingTakenDown` (Listing), `ServiceProviderTakenDown` (Directory); factories
  `ListingNotPublished::cannotTakeDown()`, `ServiceProviderNotPublished::cannotTakeDown()`.
- **Ports:** `ListingRepository::saveModeration()` (D6). `ServiceProviderRepository` unchanged (`save()`).
- **Events / VOs:** none new.

## Application layer

- `Listing`: `TakeDownListing(string $listingId)`, `ReinstateListing(string $listingId)` + handlers:
  `holdSteady(fn: get → $from = status → takeDown($clock->now()) / reinstate() → if changed:
  saveModeration($listing, $from))`. Return `bool` — `false` = overtaken (AC-14b). Malformed id →
  `ListingNotFound` (the existing `listingId()` helper shape). Injects `Clock`.
- `Directory`: `TakeDownServiceProvider(string $serviceProviderId)`, `ReinstateServiceProvider(...)` +
  handlers: `find` (malformed → `ServiceProviderNotFound`) → act → `save()` if changed.
  `OptimisticLockException` propagates (Doctrine's, the controller's to map — the port says so).
- No command carries a user id (D1, D4).
- **Idempotency:** a repeat is the aggregate's no-op (`false`, nothing written).

## Infrastructure layer

- **Persistence:** `taken_down_at` `datetimetz_immutable` nullable in `Listing.orm.xml` and
  `ServiceProvider.orm.xml`. `DoctrineListingRepository::saveModeration()` (claim + detach, copy
  `saveRenewalReminder()`). `DbalPlaces::forAdmin(?ProviderKind, ?ProviderStatus, ?OwnerId, int $page)`
  (1 statement, `COUNT(*) OVER ()`), `DbalPlaces::findForAdmin(string $id)` (1 statement; handles via
  `CASE WHEN *_shown`; rooms decoded through the existing `rooms()` helper).
  `Infrastructure/Listing/Persistence/Doctrine/DbalAdminListings`: `page(?ListingStatus, ?SellerId, int
  $page)` and `find(string $id)`, both binding `:now` from `Clock` for the Expired/live flags (never
  `now()` — `ListingIsolationTest`'s clock scan must cover the new file).
- **HTTP:**
  - `Infrastructure/Directory/Http/Controller/PlaceAdminController` — `#[Route('/admin/places')]`,
    `#[IsGranted('ROLE_ADMIN')]`: `admin_place_index` (GET ``), `admin_place_show` (GET `/{id}`),
    `admin_place_take_down` (POST `/{id}/take-down`), `admin_place_reinstate` (POST `/{id}/reinstate`).
    `requirements: ['id' => Requirement::UUID]` (Editorial's shape — an admin route-level 404 is fine).
    Query read once via `$request->query->all()`; `tryFrom` on strings only.
  - `Infrastructure/Listing/Http/Controller/ListingAdminController` — the same four under
    `/admin/listings` (`admin_listing_*`); the show page adds `DbalCategoryOutline` (Catalog's read model,
    the existing UI crossing) for the category path.
  - POST order: CSRF (403) → handler → map: `*NotFound` → 404; `*NotPublished` → flash error;
    `OptimisticLockException` / `false` → flash "changed at the same moment"; else success flash → 303 to show.
  - Owner side: `SellController` maps `ListingTakenDown` → 422 root error; `MyPlacesController` maps
    `ServiceProviderTakenDown` → 422 root error (edit + publish). Both pages pass `taken_down` to the form
    options so "Save and publish" is not rendered (`with_publish` / `published` options today).
    `listing/drafts.html.twig` and `directory/mine.html.twig` render `status.label` (the read models
    return the enum — `DbalSellerDrafts::forSeller()` returns the string today: switch it to
    `ListingStatus::from()`), no controls for `taken_down`.
- **Templates:** `templates/directory/admin/{index,show}.html.twig`, `templates/listing/admin/{index,show}.html.twig`,
  all `{% extends 'admin/layout.html.twig' %}`. Two 6-line pagers, copied (`ponytail:` extract a macro at
  the third — `admin-users` is it).
- **Layout:** two menu sections in `admin/layout.html.twig` (Directory: All places + `enum_cases(ProviderKind)`;
  Listings: All listings); active logic `route starts with 'admin_place_' and kind is empty`.
- **`admin.css`:** `@source "../../templates/directory/admin";` and `@source "../../templates/listing/admin";`.
- **DI:** autowired; no new alias (no new port).
- **Async / external:** none.

## Interface boundary & input contract

| Route | Method | Input | Accepts | Rejects |
|---|---|---|---|---|
| `/admin/places` | GET | `kind`, `status`, `owner`, `page` | enum values / UUID / 1…10 000 | anything else → dropped |
| `/admin/listings` | GET | `status`, `seller`, `page` | same | dropped |
| `/admin/{places,listings}/{id}` | GET | `id` | UUID | 404 |
| `…/{id}/take-down`, `…/{id}/reinstate` | POST | `_token` (per id) | valid | 403 first |

## Data & migrations

- One migration: `ALTER TABLE listing_listing ADD taken_down_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL`;
  same on `directory_service_provider`. No backfill, no index, no CHECK (one writer per table).
  **Migrate before or with the code** (the mapped column). Rollback drops every take-down instant
  (rows stay `taken_down`, which still hydrates).
- No personal data added (an instant). Erasure list unchanged.

## Test plan

- **Domain unit:** `ListingModerationTest`, `ServiceProviderModerationTest` — every status × take-down /
  reinstate / publish / withdraw / revise / renew; `takenDownAt` set once, kept by reinstate.
- **Application/Feature (DAMA):** `AdminPlacesTest`, `AdminListingsTest` (lists, filters incl. hostile
  shapes, budgets via `QueryRecordingStatement`, menu `aria-current`); `ModerateListingTest` (AC-8…AC-11,
  AC-14a with a seller revise committed between load and write — drive the handler with a test double
  for `ListingRepository::get()` that commits the seller's revise first, or two connections;
  AC-14b by flipping the status with raw SQL in between); `ModeratePlaceTest` (AC-13 via two loads +
  flush, the `MyPlacesTest` shape); `TakenDownOwnerSideTest` (AC-16…AC-19); additions to
  `PublicListingTest`, `PlacesIndexTest`, `BrowseListingsTest`, `SearchHitTest`, renewal selection,
  `StatusBlindGuardsTest`, `CategoryTreeLockTest`, `AdminLayoutTest`.
- **Performance:** statement budgets only (AC-2, AC-5, AC-6). No benchmark: `/browse` SQL unchanged.

## Risks / open questions

- **Risk:** the D6 seller-overwrite race (documented ceiling). **Risk:** someone "simplifies" reinstate to
  `Published` — D3's comment at the call site + mutation (h).
- **Q1 (owner):** take-down blocks re-publishing (this plan) — or the smallest model, admin withdraw =
  plain `Withdrawn` the owner can undo? Lean: block. Word: "Take down" in the UI, or "Withdraw (moderator)"?
- **Q2 (owner):** audit *when* only, `who` before a second admin (D4)? Lean: yes.
- **Q3 (owner):** owner mail on take-down — follow-up slice, or this one? Lean: follow-up (needs an
  event + Identity's mail adapter, ADR-0029/0030 shapes).
- **Q4 (owner):** a free-text reason shown to the owner? Lean: no (it is a public-ish statement about a
  person; needs wording rules); comes with Q3 if wanted.
- **Q5 (owner):** allow taking down a **withdrawn** item (stops a re-publish of something already
  pulled)? Lean: yes — the same "was public" rule as withdraw.

### Owner answers (2026-12-21, plan approved)

The owner accepted the planner's lean on every question:
- **Q1:** take-down is a new `TakenDown` status the owner cannot publish out of (not plain `Withdrawn`); the button reads **"Take down"**.
- **Q2:** record *when* (`taken_down_at`), not *who*; `taken_down_by` before a second admin.
- **Q3:** no owner mail in this slice (follow-up `moderation-notice`).
- **Q4:** no reason field.
- **Q5:** an already-withdrawn item can be taken down.

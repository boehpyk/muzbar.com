# Technical Plan: place-photos

> The *how*. **Verified** = read in the code or run on 2026-12-26. Everything else is marked as an assumption.
> Paths are relative to `src/`.

## What is shared, copied and reused

| Piece | Choice | Reason |
|---|---|---|
| `Infrastructure/Media` (store, sweep) | **Reused unchanged** | It knows no context (ADR-0046 d.2). nginx serves any directory under `/media/` |
| `Photo`, `Photos`, three exceptions, port `PhotoFiles` | **Copied** into Directory, each docblock naming its twin | Directory imports nothing from another context (ADR-0036 d.1, `DirectoryIsolationTest`). The cap, the messages and one rule (D2, no-op cover) already differ |
| DBAL type, adapter, form type, controller | **Copied** | They translate to the context's own types, exceptions and routes |
| Gallery and controls markup, with its SCSS | **Shared**: two partials | Two real callers, and 5g and 5h will change the same markup for both. Accessibility is fixed once |
| Admin photo list | Copied (12 lines) | Tailwind, admin only, different words |
| Upload limiter | **Shared** | It protects the box, not a context (D5) |

## Decisions

**D1. Photos are values of `ServiceProvider`, in one `jsonb` column.** ADR-0047 d.1's test gives the same answer: nothing points at a
photo, there are at most ten, and a new upload is a new key. So a value, not an inner entity with an id like `Room`.

`photos jsonb NOT NULL DEFAULT '[]'` = `[{"key","width","height"}]` through `ServiceProviderPhotosType` (`directory_photos`): the one encoder and decoder,
loud on a malformed row. The keys are frozen because the sweep's SQL names `key`. **The default stays**, as for listings and unlike `rooms`:
the previous image must still insert between migration and deploy, or after a rollback.

`Photos` is a small immutable class, not a `list<Photo>` as rooms are: D-26 has one home, and the read models hand the same type to the
templates. Doctrine compares fields by `===` (`vendor/doctrine/orm/src/UnitOfWork.php`, "skip if value haven't changed"), so a **new object** is a
change, and one `UPDATE` writes `photos` and checks and bumps `version`. It must be replaced, never mutated.

**D2. The guard is the existing `version`. The roadmap is followed.**

| | `version` (chosen) | Row lock, as listings | Compare-and-set |
|---|---|---|---|
| New code | None: `find()` and `save()` | `getLocked()`, plus a transactional port, which Directory does not have | A new write method and a retry |
| Parallel uploads | The second is refused **only if it loads before the first has saved** | The second waits | Retry |
| Other writers of the row | Already answer a conflict | Two mechanisms on one row | Two mechanisms |

ADR-0036 already weighed `SELECT … FOR UPDATE` for this aggregate and rejected it for its cost. ADR-0047 chose the lock because `listing_listing` has no
`version` and adding one would touch every other writer. Neither reason is true here.

*The refusal is rare because of where the row is read.* The handler stores the files **first** and loads the place **after**. The ~1.5 s of decoding is therefore outside
the guarded window, which is one `SELECT` and one `UPDATE`: some milliseconds (estimate). Loading first would turn every edit made during an upload into a conflict.

*What each path answers on `OptimisticLockException`* (it closes the EntityManager, so nothing reads through it afterwards):

| Path | Answer | Files |
|---|---|---|
| Owner adds | 303, *This place was changed at the same moment. Check the photos below and add yours again if it is missing.* | kept, for the sweep (D3) |
| Owner removes / makes cover | 303, *This place was changed at the same moment. Check the photos below and try again.* | untouched: discarding comes after the save |
| Admin removes | 303, the controller's existing `RACED` flash | untouched |
| Admin takes down, an upload saved first | existing 303 + `RACED` (`PlaceAdminController.php:91`); the admin presses again | – |
| Place form save, a photo saved first | existing 409, typed input intact (`MyPlacesController.php:190`) | – |
| Room add, edit, remove, a photo saved first | existing 409 / 303 (`PlaceRoomsController.php:101`, `:151`, `:180`) | – |

*The 409 is not "the form was open while a photo was added".* The form carries no version (ADR-0036, by design) and `revise()` loads the place fresh, never assigning `$photos`. Only two requests
overlapping within milliseconds conflict. So the ordinary case, form in one tab and photos in another, keeps both.

*No retry.* The EntityManager is closed, so a retry needs a second one inside the handler's reach, for a window of milliseconds that needs two requests of the same person, or that person and an
admin. 5g sends its files in turn, so it does not meet itself. `ponytail:` retry once, if the flash ever shows up in practice.

*A change that changes nothing writes nothing* (D-18's rule): removing an unknown key does not assign, and `Photos::withCover()` returns `$this` for the current cover. **This differs from Listing's
twin, which returns a new object**: there it costs one harmless `UPDATE`, here it would bump `version` and refuse somebody's save. The docblock says so.

**D3. Order across files and row, and who discards.**

| Act | Order | Left by a crash |
|---|---|---|
| Add | store files → load → decide → save | two orphans |
| Remove (owner or admin) | load → save → discard | two orphans |
| Make cover | load → save | nothing |
| **Erase account** | lock rows → **discard → delete rows** → commit | rows naming missing files, found again by the next run |

`catch (\DomainException)` → discard → rethrow, as in `AddListingPhotoHandler`: a full place, an erased one or a wrong owner proves that nothing was committed.

*A conflict does **not** discard; the sweep does.* It looks like proof, and is not. **Verified:** Doctrine throws the same `OptimisticLockException` when the `COMMIT` itself fails
(`UnitOfWork.php`, `throw new OptimisticLockException('Commit failed', null, …)`), and then the row may name the files. Discarding would risk what M-4 exists to prevent: a public page with a broken picture and no
original. It would also need Doctrine's class translated for the Application layer, against the port's stated contract (`ServiceProviderRepository::save()`). The price is two files for up to 8 days, in a rare case. This is also why the
flash says "if it is missing".

**D4. Every status, for the owner and the moderator.** Rooms already work so (D-17). A taken-down place's owner must be able to remove the offending photo; adding one there is harmless, because the
page is a 404 and a reinstate goes to `Withdrawn`. A moderator may remove from a draft too: a draft's files are public to whoever has the URL. `removePhotoAsModerator()` takes no `OwnerId` (ADR-0042 d.1). Not
recorded, nobody is told, as for listings. `publishedAt` never moves: it is the order of `/places` (D-22), so moving it would be a free bump.

**D5. One upload limit for both contexts: 100 per member per 24 hours.** What is limited is a core and the disk of one box: ~1.5 s and ~0.4 MB per upload (5d's estimates). A second bucket of 100 would double what one
account can cost, with the disk at 85 %. 100 fits: ten places (the cap, D-11) of ten photos. `listing_photo_upload` is **renamed `photo_upload`**: one block in `rate_limiter.yaml`, one constructor argument, one test
line (`ListingPhotoSellerTest.php:164`). Consumed in `ListingPhotoController::add()`'s order: owner → form → full → **limiter** → handler. Keyed by the account id, never the IP.

**D6. HTTP: `PlacePhotosController` under `/my-places/{id}/photos`, every answer a 303 with a flash.** As ADR-0047's slice (its plan D8): the form holds only a file, which a browser never refills. Its own route, because over `post_max_size`
Symfony marks *every* form the page handles as submitted. `^/my-places(/|$)` in `security.yaml` already covers it, plus `#[IsGranted('ROLE_USER')]`. Upload: `findOwned()` **before** the form, so Bob gets a
404 and not a CSRF message. Remove and cover: token first, then `findOwned()` (`PlaceRoomsController::remove()`'s order). `{key}` has no route requirement.

The redirect has **no `#photos` fragment**, unlike rooms' `#rooms`: refusals are flashes at the top of the page, and a fragment would scroll past them. For the same reason the Photos section stands
**above** the place form. So `form` is no longer the first form on the edit page: tests select `form[name="service_provider_form"]` (`MyPlacesTest.php:907` breaks otherwise).

**D7. Shared templates.** `templates/_photo_gallery.html.twig` and `templates/_photo_manager.html.twig`, moved out of `listing/show` and `listing/edit`. A partial knows no context, route or directory; the caller prepares
each photo, and passes `with_context = false`:

```twig
{{ include('_photo_gallery.html.twig', {title: place.name, photos: place.photos.toList|map(p => {
    width: p.width, height: p.height, large: place_photo(p.key, 'large'), thumb: place_photo(p.key, 'thumb'),
})}, with_context = false) }}
```

The manager takes `title`, `photos` (with `cover_url`, `cover_token`, `remove_url`, `remove_token` added), `intro`, `full_message` (null when there is room) and `form`. Its CSS classes in `_components.scss` become neutral
(`photo-gallery`, `photo-manager`, …), and three listing test selectors follow (`ListingPhotoPublicTest.php:149`, `ListingPhotoSellerTest.php:695`, `:698`). `add-photos` and `og:image` stay in the pages.

Directory needs its own Twig function, `place_photo(key, size)`: `DirectoryIsolationTest` refuses any `listing_*` name under `templates/directory`.

**D8. Reads. No new statement anywhere.** `findPublished()`, `findOwned()`, `ownedBy()` and `findForAdmin()` add `photos` to their column list, decoded through `ServiceProviderPhotosType`. `forAdmin()` does not.

*`/places` must not carry the column through its window count.* **Measured** (dev box, PostgreSQL 16, temp table in a rolled-back transaction, 10 000 places of 10 photos, 968 bytes each, `work_mem` 4 MB):

| Statement | Execution | Temp blocks |
|---|---|---|
| Today | 12.5 ms | 0 |
| `photos` in the select list | 27.6 – 30.0 ms | 1 221 written |
| `photos->0` in the select list | 25.4 – 31.3 ms | 1 221 written |
| `(SELECT c.photos FROM directory_service_provider c WHERE c.id = p.id) AS photos` | **11.2 – 11.3 ms** | 0 |

`COUNT(*) OVER ()` keeps every matching row, photos included, and spills to disk, past ADR-0038's 20 ms. The subselect runs after the `LIMIT`, 20 times, by primary key. It is one line in the same statement, so the
one-statement rule holds, and it reads only rows the `WHERE status = 'published'` returned. The whole list is decoded for its cover, so there is no second decoder.

**D9. Pages.**

| Page | Shows | Notes |
|---|---|---|
| `/places` card | thumbnail, or an empty box of the same size | A fixed 5 rem box: no layout shift, in the grid, the plain list and the phone strip. Inside the `h2` link, as on `/browse`. A `<span aria-hidden="true">`, since a `div` is not allowed in a heading |
| Map and pins | nothing | No popup exists. The script reads `h2`'s text for the pin's title, and an image with `alt=""` adds none |
| `/places/{id}` | gallery, first in `article.place` after the heading; `og:image` in `{% block head %}` | `width` and `height` are the large file's in both sizes |
| `/my-places` | thumbnail with `alt=""` when there is one | |
| Edit page | the manager | Also on the 422 and the 409. The 409's photos come from the row read before the save, so nothing reads through the closed EntityManager |

Alt text is derived, `Photo {n} of {total}: {name}`, for ADR-0047's slice's reason: it says what is known.

**D10. Media directory `places`** (the URL shows it, and URLs say *place*). `PlacePhotoFiles` implements `PhotoFiles` and `MediaReferences`, tagged by `_instanceof`: no wiring for the sweep. `SELECT p->>'key' FROM
directory_service_provider, jsonb_array_elements(photos) p`, every status.

*Zero photos:* an empty directory is no problem. One orphan older than 7 days while **no** place has a photo stops the **whole** sweep, listings and articles too, with a daily `critical`. It is likelier here than for listings, because there
are fewer places. Accepted, not patched: M-5 must not get exceptions. Refused uploads discard their files, and the deploy check leaves one real photo in place.

**D11. Erasure: files first (ADR-0047 d.4).** `DirectoryPersonalData` is one `DELETE` today and gets a DBAL `transactional()`: `SELECT photos … WHERE owner_id = :person FOR UPDATE` → discard → `DELETE`. DBAL's, not the EntityManager's.

| An upload at that moment | Result |
|---|---|
| is still decoding | loads nothing → `ServiceProviderNotFound` → discards its own files |
| has written but not committed | the `FOR UPDATE` waits, then sees the new photo |
| has loaded but not written | its `UPDATE` waits, then matches no row → conflict → **its files wait for the sweep** |

The last case is milliseconds wide and leaves files whose URL was never shown to anyone. It joins ADR-0044's accepted residual (a request already in flight). `ErasureCompletenessTest` cannot see files, so AC-18 has its own test.

**D12. No new ADR.** Every decision here applies an accepted one, and ADR-0047's own plan named this slice ("`version` replaces the lock"). ADR-0048 stays free. Dated amendments instead:

- **0036:** D-26…D-29; four more write paths answer a conflict; what `OptimisticLockException` does not prove.
- **0038:** `/places` shows covers; the subselect and its measurement.
- **0042:** a moderator removes a place's photo. **0044:** Directory's holder deletes files first, and D11's residual.
- **0047:** places use the `version`, and why both are right; the shared limiter.

If the owner prefers the lock (Q1), that **does** need ADR-0048: it gives Directory a transactional port and reverses a rejected alternative of ADR-0036.

## Domain layer (pure PHP)

- **Aggregate:** `ServiceProvider` owns D-26 to D-29. `private Photos $photos`, set to `Photos::none()` in the constructor; `register()` keeps its signature. `addPhoto(OwnerId, Photo): void`,
  `removePhoto(OwnerId, string $key): ?Photo`, `makePhotoCover(OwnerId, string $key): void`, `removePhotoAsModerator(string $key): ?Photo`, `photos(): Photos`. D-2 first in every owner method. No other method assigns `$photos`.
- **Value objects:** `Photo` (`of(key, width, height)`), `Photos` (`MAX = 10`; `none()`, `of(…)`, `with()`, `without()`, `withCover()`, `find()`, `cover()`, `isFull()`, `toList()`). Immutable.
- **Exceptions:** `InvalidPhoto` (unusable, too large, too many pixels, malformed), `TooManyPhotos` (`MESSAGE`), `PhotoNotFound`.
- **Domain events:** none. Nothing listens (ADR-0008, ADR-0036 d.9).
- **Ports:** new `PhotoFiles`: `keep(string $uploadedFile): Photo`, `discard(Photo ...$photos): void` (never throws). `ServiceProviderRepository` **does not change**.

## Application layer

| Command | Handler |
|---|---|
| `AddPhoto(serviceProviderId, ownerId, uploadedFile)` | ids → `keep()` → `find()` → `addPhoto()` → `save()`; D3's catch |
| `RemovePhoto(serviceProviderId, ownerId, key)` | `find()` → `removePhoto()` → `save()` and `discard()` only if something was removed |
| `MakePhotoCover(serviceProviderId, ownerId, key)` | `find()` → `makePhotoCover()` → `save()` |
| `RemovePhotoAsModerator(serviceProviderId, key)` | as remove, without an owner |

Transaction boundary: the one flush in `save()`. A malformed id is `ServiceProviderNotFound`. Idempotency: remove and make cover are; add is not.

## Infrastructure layer

- **Persistence:** `ServiceProviderPhotosType` and its registration, mapping, migration, five reads in `DbalPlaces`.
- **Media:** `Infrastructure/Directory/Media/PlacePhotoFiles` (adapter, sweep references, Twig function). The port's alias in `services.yaml`.
- **HTTP / UI:** `PlacePhotosController`, `PlacePhotoFormType`, one action on `PlaceAdminController`, `photoForm` in `MyPlacesController::page()` when there is a place; the templates of D7 and D9. SCSS for public, Tailwind for admin.
- **Async / schedule / external:** none. **JavaScript:** none, so no Dockerfile or `deploy.yml` line.

## Interface boundary & input contract

| Route | Accepts | Answers |
|---|---|---|
| `POST /my-places/{id}/photos` (`app_place_photo_add`) | `place_photo_form[file, _token]`, `accept="image/jpeg,image/png,image/webp"` | 303 · 404 |
| `POST /my-places/{id}/photos/{key}/remove` (`app_place_photo_remove`) | `_token` (`remove-place-photo-{key}`) | 303 · 403 · 404 |
| `POST /my-places/{id}/photos/{key}/cover` (`app_place_photo_cover`) | `_token` (`cover-place-photo-{key}`) | 303 · 403 · 404 |
| `POST /admin/places/{id}/photos/{key}/remove` (`admin_place_photo_remove`) | `_token` (`remove-place-photo-{key}`) | 303 · 403 · 404 |
| `GET /media/places/{key}-{large\|thumb}.webp` | nginx only | 200 · 404 |

The owner id comes only from the session. The client's file name and MIME type are never read.

## Data & migrations

`ALTER TABLE directory_service_provider ADD photos JSONB DEFAULT '[]' NOT NULL`, the default declared in the mapping too. A constant default does not rewrite the table. No index: only the sweep reads across rows. No new table, so
nothing new to classify for erasure. **Migrate before or with the code**: every Directory page fails without the column, and the sweep in an unmigrated worker throws and deletes nothing.

Rolling back: the listing-photos image runs on the new schema, and to its sweep `places/` is an unclaimed directory, never touched. Rolling the **migration** back drops every reference to the files, and the sweep then refuses to run.

## Operations

- **listing-photos (#77) comes first.** It is merged but was not deployed on 2026-12-26: disk space, its benchmark and hand checks are open. `main` holds both once this merges, so an image from `main` deploys both and inherits those checks. Recommended: deploy #77, then merge this
  (Q3). The two migrations run in order (`Version20261226160000`, then this one).
- **Disk: about 85 % used on 2026-12-26**, `low` from 90 %. Estimate at ~0.4 MB per photo: 4 MB per full place, 40 MB per member at the cap, 400 MB for 100 full places, and **each `media.dump` kept on the box doubles it**. Small beside listings, but it is the
  same disk PostgreSQL needs. Do not deploy above 85 % without making room; record `df -h` and `du -sh` of the volume.
- **The search benchmark needs no re-run for this slice.** `Infrastructure/Search` and the benchmark name nothing of Directory (verified by search), and `/browse`'s query and template do not change. Its SCSS file does, only by renamed classes `/browse` does not use. The run owed by #77 is still owed.
- **Rehearsal step 5b** in docs/infrastructure.md names the owners by hand: add `places/` to both the key list and the expected count.

## Test plan

- **Domain unit:** AC-1 to AC-3.
- **Application/integration:** handlers with a recording `PhotoFiles` and repository for the order (AC-21, AC-22); conflicts with the existing technique of a `version = version + 1` fired between load and save (`MyPlacesTest`, `anotherWindowSavesFirst()`) (AC-19, AC-20); schema (AC-24); erasure
  (AC-18, `ListingPhotoRemovalTest`'s shape); sweep (AC-23).
- **Functional:** AC-4 to AC-15, AC-17, with `ClearsMediaDir`, `ClearsRateLimiters`, small `BuildsImages` files. The limit is used up through `limiter.photo_upload`. The parts of `HandlesListingPhotos` that name no table are reused; no new framework.
- **By hand:** 10 parallel uploads to an empty place: photos = successes, no photo lost, every other answer is the conflict flash; JavaScript off; keyboard and screen reader; a phone, with the card strip; layout shift; AC-16.
- **Mutations:** (a) load before `keep()`; (b) no discard on a domain refusal; (c) discard on a conflict; (d) discard before `save()` on remove; (e) `>` for `>=` at 10; (f) `withCover()` always a new object; (g) D-2 after the cap; (h) each of the four `OptimisticLockException` catches removed; (i) limiter before the full
  check; (j) a second limiter bucket; (k) erasure rows first; (l) `FOR UPDATE` dropped (by hand: DAMA has one connection); (m) sweep query filtered by status; (n) `photos` in the outer select list of `/places` (by hand, AC-16); (o) relative `og:image`; (p) token before ownership on upload; (q) `owner_id` in a public read.

## Risks / open questions

1. A photo of a withdrawn or taken-down place stays public to whoever has the URL (settled, ADR-0046 d.9). A moderator must remove the photo too.
2. A business's photos may show people or belong to somebody else. As with listings, the tools are removal and take-down.
3. One malformed stored photo fails the whole `/places` page. Only our encoder writes the column.
4. Moving the listing markup into partials touches pages that are merged but not yet hand-checked in production. AC-25 is the guard; copying instead would avoid it at the price of changing two files for each of 5g and 5h.

Owner questions, each with a recommended default:

- **Q1.** Keep the roadmap's `version` as the guard, accepting that two saves within milliseconds ask one person to try again? Default: **yes** (D2).
- **Q2.** One shared limit of 100 uploads per member per 24 hours for listings and places? Default: **yes** (D5).
- **Q3.** Deploy listing-photos before merging this? Default: **yes**. Otherwise both ship in one deploy, with all of #77's open checks.
- **Q4.** Share the gallery and controls as two partials, renaming the merged listing CSS classes? Default: **yes** (D7).

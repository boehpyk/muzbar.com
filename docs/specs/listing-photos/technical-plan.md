# Technical Plan: listing-photos

> The *how*. **Verified** = read in the code or run on 2026-12-26 against the dev database in a rolled-back
> transaction (Doctrine ORM 3.6.7). Everything else is marked as an assumption.

## Decisions

**D1. Photos are values of `Listing`, in one `jsonb` column.** ADR-0017's test: a part leaves when it has its own
references or an unbounded count.

| | Photos | Rooms (ADR-0037) | Attribute values (ADR-0020) |
|---|---|---|---|
| Referenced from outside? | No | No | No, but Search joins them by option id |
| Bounded? | Yes, 5 | Yes, 20 | Yes |
| Changes while staying itself? | **No**: a new upload is a new key | Yes → inner entity with an id | No |
| Stored as | `jsonb` list | `jsonb` list | typed table |

So: a value object `Photo`, not an entity, and no table. A table would add a delete rule, an erasure entry, a hydration
listener and a second read per page, for a query nobody makes. The list is its own small class, `Photos`, because
L-39 has one home and the read models hand the same type to the templates (`photos.cover`).

`photos jsonb NOT NULL DEFAULT '[]'` = `[{"key","width","height"}]` through `ListingPhotosType` (`HeaderImageType`'s
shape: the one encoder and decoder, loud on a malformed row; keys frozen because SQL names `key`). **The default stays**,
unlike `rooms`, whose migration drops it: raw `INSERT`s exist in tests, and
the previous image must still be able to insert between migration and deploy, or after a rollback.

**D2. A row lock, on a fresh read, writing one column.** Two additions to `ListingRepository`:

```php
/** Locks the row until the transaction ends, then reads it. @throws ListingNotFound */
public function getLocked(ListingId $id): Listing;

/** Writes ONLY the photos of a listing obtained from getLocked(), and detaches it. */
public function savePhotos(Listing $listing): void;
```

*Why the lock and not the alternatives.* A `version` (rooms) refuses the second of two parallel uploads, after its
seller waited for it. A compare-and-set (`saveModeration()`) would need a retry loop. A lock makes the second one
wait a few milliseconds and then decide on the true count.

*The lock alone is not enough. Verified:*

- A plain `find()` of an already loaded listing returns the **old** copy. `find(…, LockMode::PESSIMISTIC_WRITE)`
  refreshes the same object (`EntityManager.php:338-343`).
- If the row was **deleted**, that locked `find()` returns the stale object, not `null`. So `getLocked()` calls the
  existing `lockRow()` first, which throws `ListingNotFound`, and then the locked `find()`. `lockRow()` changes its
  parameter to `ListingId`.
- Under READ COMMITTED the attribute values, loaded by the `postLoad` listener in a later statement, are fresh too.

*Can an ordinary save overwrite the photos? No. Verified:* Doctrine compares each field with the loaded original by
`===` (`UnitOfWork.php:684`), and an untouched listing has an empty change set. `revise()`, `publish()`, `renew()` and
`withdraw()` never assign `$photos`, so their `UPDATE` does not name the column, however old their copy is.
`saveModeration()` and `saveRenewalReminder()` name their own columns. `writeValues()` rewrites values only. This rests
on `$photos` being **replaced, never mutated**, and on nobody but the photo methods assigning it (AC-21).

*Can the photo write overwrite them? No:* `savePhotos()` is one `UPDATE … SET photos = :photos WHERE id = :id`. Not
`save()`, although under the lock it would be correct: it would rewrite every attribute value for nothing, and the rule
"never `save()` a moderated listing" stays free of exceptions.

| Concurrent writer | How it meets a photo write |
|---|---|
| Edit form, publish, renew, withdraw | Its `UPDATE` or `lockRow()` waits for ours, or ours for its commit. Different columns |
| Take down, reinstate, reminder (compare-and-set) | The `UPDATE` waits, then re-checks its `WHERE` on the new row. Different columns |
| Admin delete, erasure | They hold the row; then `lockRow()` finds nothing → `ListingNotFound` |
| A Catalog write | Waits on the tree lock as for every listing write; ours lasts milliseconds |

Lock order is always tree lock (shared), then row: no deadlock with `save()`, `remove()` or erasure.

*Still inside `holdSteady()`*, though no catalog fact is read: it is the transaction, and "every Listing write" has no
exceptions (ADR-0019 d.5).

`getLocked()` would also close ADR-0042 d.6's known gap (a seller's withdraw overwriting a take-down). **Not done here**;
recorded in ADR-0047 as the cheap fix.

**D3. Order across files and row, and what a crash leaves.**

| Act | Order | Left by a crash |
|---|---|---|
| Add | decode and store files (~1.5 s, **no transaction open**) → lock → decide → commit | two orphans |
| Remove (seller or admin) | lock → row → commit → discard | two orphans |
| Make cover | row only | nothing |
| Delete listing | lock → rows → commit → discard | orphans |
| **Erase account** | lock → **discard → rows** → commit | rows naming missing files, found again by the next run |

- *Discard after `holdSteady()` returns, never inside it*: the closure returns the removed `Photo`. It is the rule for
  events (ADR-0021 d.5) for the same reason: inside, the row is not committed yet.
- *A refused add discards its own files* (`catch (\DomainException)` → discard → rethrow). 5c leaves that to the sweep,
  but there a refusal could not follow the files; here a full listing or a deleted one can. A domain refusal proves
  that nothing was committed. Any other exception does not (the commit may have succeeded), so it cleans up nothing.
- *L-42*: "make cover" rewrites the list without new files, which is what `redescribeHeaderImage()` guards with a
  compare-and-set. Here the lock does it: the list written is the list read.

**D4. Every state, for the seller.** The states are `Draft`, `Published` (live or expired, a predicate), `Withdrawn` and
`TakenDown`; there is no "sold". `revise()` is allowed in all of them, taken down included (L-37), and photos follow
it: a seller must be able to remove the offending photo. A photo write is not a revise, so no L-13 check: a published
listing whose category gained a required detail may still lose a photo.

Nothing else moves. Listing has **no `updatedAt`** (verified). Moving `publishedAt` would be a free bump, which is a
paid feature later. The search text trigger fires only on `UPDATE OF title, description` (`Version20261123120000`), and
an alert is matched on `ListingPublished` only.

**D5. Moderation.** `Listing::removePhotoAsModerator(string $key): ?Photo`, without a `SellerId` (ADR-0042 d.1), in every
status. Unlike `takeDown()`, a draft is allowed: a draft was never public, but its files are, to anyone with the URL.
It cannot make anything public: the photo that becomes the cover was already on the page. Written by `savePhotos()`.

**Not recorded, nobody told**: admin delete, which is stronger, records nothing either, and there is one admin. A log line
would hold ids nobody reads. The admin page says that "Take down" hides the page but keeps the files.

**D6. Erasure deletes files first, against M-4, on purpose.** Two rules meet: ADR-0046 d.7 (files after the row) and
ADR-0044 d.3 (delete what is found through a row before that row). The second wins here. With the row gone first, a crash
leaves a person's photos on the site for up to 8 days, and a second run cannot find them. With files first, the leftover
is a broken picture on a listing about to disappear, and running it again finishes.

`ListingPersonalData`, inside its `holdSteady()`: `SELECT photos … WHERE seller_id = :person FOR UPDATE` → discard →
the existing deletes. `FOR UPDATE` makes a photo being committed visible, and one after it meets a missing row and
discards itself. `discard()` never throws; a file that cannot be deleted is logged and left to the sweep.

`ErasureCompletenessTest` cannot see files, so AC-18 has its own test. Not reached: media archives (as with database dumps).
After restoring one, erasing again removes the rows, and the sweep the files.

**D7. The limit: 100 uploads per 24 hours, per user id.** `listing_photo_upload`, `sliding_window`, in `rate_limiter.yaml`,
consumed in the controller like the others. Keyed by the account, never the IP (the seller-contact reasoning).

- *One daily limit, not an hourly one.* It bounds both costs at once: about 150 s of one core and 40 MB of disk per user
  per day (assuming ~0.4 MB per photo). 60 an hour would allow 1,440 a day. 100 is twenty full listings in a day.
- *Order:* owner → form (CSRF, file present, size) → `photos.isFull()` → **limiter** → handler. A wrong file type does
  cost a token: it is found by the store, partly by decoding, which is the cost being limited.
- *Not covered:* one user sending five uploads at once can fill the FPM pool (`pm.max_children = 5`, verified in the
  container) for about two seconds. nginx buffers the body first, so a slow upload holds no PHP process.
  `ponytail:` add a per-user lock if it ever shows in the logs.

**D8. HTTP: every answer is a 303 with a flash, refusals included.** Not 5c's 422 re-render. Reasons:

- Nothing typed would be lost: the form has only a file, which a browser never refills.
- A 422 under `/sell/drafts/{id}/photos` would render the listing's Live Component under another URL. Its form has no
  `action` on purpose and a morph rebuilds it without one, so the next "Save changes" would post the listing to the
  photo route. `withdraw` and `renew` already answer refusals this way.

The upload is still a **Symfony form**, for 5c's reason: it turns a POST over `post_max_size` into "too large" instead of
a CSRF error. The controller puts the form's first error into the flash. Remove and make cover are plain CSRF POSTs like
`withdraw()`: token, lookup, handler. `{key}` has no route requirement; a malformed one is simply not in the list.

The Photos section stands **above** the listing form, so the flash at the top of the page is next to it.

**D9. Alt text is derived: `Photo {n} of {total}: {title}`.** We cannot know what a photo shows, and a required field per
photo would slow the three-minute listing. It says what is true: which photo, of what. On "Your listings" `alt=""`,
because the title is beside it. `og:image:alt` is the title.

**D10. Pages.** Photos ride statements that exist: `DbalSellerDrafts::COLUMNS` (list and edit), `findPublished()`,
`DbalAdminListings::find()`. Each returns a `Photos`. A Twig function `listing_photo(photo, 'large'|'thumb')`, like
`article_image()`. `width` and `height` are the large file's in both sizes (same ratio). SCSS for public, Tailwind for admin.

*The "Add photos" link.* The public page never learns who the seller is, so the link travels in the session: on publish
without photos the controller adds a flash of type `add-photos` holding the listing id. `show.html.twig` overrides
`{% block flashes %}`: it takes that type first, then `parent()`, then prints the link. It stays outside `article.listing`.

**D11. The sweep.** `ListingPhotoFiles` implements `MediaReferences` (tagged by `_instanceof`, no wiring), directory
`listings`, `SELECT p->>'key' FROM listing_listing, jsonb_array_elements(photos) p`, every status. Until now `listings/` was
unclaimed, so nothing changes for `articles`. M-5's guard now has a likelier trigger: while no listing has a photo, an
orphan older than 7 days stops the whole sweep and reports `critical` daily. Accepted: one photo ends it.

**D12. ADR.** **A new one: ADR-0047**, `listing-photos-values-on-the-listing-changed-under-a-row-lock-erasure-deletes-files-first`.
An amendment to 0046 is not enough: D1, D2 and D5 are about Listing, D2 is a third concurrency pattern that others will
copy, and D6 is an exception to an accepted decision. Dated amendments: **0046** (d.7's exception; refusals discard),
**0044** (files in a holder), **0042** (a moderator removes a photo; the cheap fix for d.6), **0019** (`getLocked()`).

**D13. What later slices need, and why nothing here blocks them.**

- *5f:* copies `Photo` and `Photos` into Directory; `version` replaces the lock. Nothing is shared but `MediaStore`.
- *5g:* one request per file on this same route. A script needs an answer it can read, so 5g adds a JSON reply; the 303 stays.
- *5h:* one method on `Photos` that takes all keys. "Make cover" then becomes a special case.

**D14. Covers on `/browse` (5e, added 2026-12-26).** `PostgresSearch::HIT_COLUMNS` gains `l.photos->0 AS cover`, one expression
on a row the hits statement already reads: no join, no new statement, and nothing in `matching()`. `ListingHit` gains
`?Cover`, Search's own small value object (key, width, height); Domain/Search never imports Listing's `Photo`.

- `hit()` shares the columns, so the alert matcher reads the cover and ignores it. A second column list would cost more.
- The Twig function takes the **key**: `listing_photo(key, 'large'|'thumb')`. Both contexts' values can then use it.
- *Cost.* Rows grow by up to ~0.4 KB (estimate) and B1 scans the whole table, so the benchmark must see photos. The seeder
  gives three listings in four 1 to 5 photos through `getLocked()`, `addPhoto()` and `savePhotos()`: lawful rows without files
  (it measures the page, not nginx). Keys and counts come from hashes of the seed and row, **never `mt_rand`**, or B1 to B9 change.
- *If a scenario fails*, read the plan first (ADR-0026 d.4). The likely fix is to fetch covers for the 24 ids after `LIMIT`.
- `photos` joins the columns to grep in `Infrastructure/Search/` on a rename. `ListingIsolationTest` already admits that directory.

## Domain layer

- `ValueObject/Photo` (`of(key, width, height)`), `ValueObject/Photos` (`MAX = 5`; `none()`, `of(…)`, `with()`, `without()`,
  `withCover()`, `find()`, `cover()`, `isFull()`, `toList()`), immutable.
- Exceptions: `InvalidPhoto` (unusable, too large, too many pixels, malformed), `TooManyPhotos`, `PhotoNotFound`.
- `Listing`: `private Photos $photos`, set to `Photos::none()` by `draft()`, whose signature is unchanged; `addPhoto(SellerId, Photo)`,
  `removePhoto(SellerId, string): ?Photo`, `makeCover(SellerId, string)`, `removePhotoAsModerator(string): ?Photo`, `photos()`.
  L-6 first in every seller method. **No event**: nothing listens (ADR-0008).
- Port `PhotoFiles`: `keep(string $uploadedFile): Photo`, `discard(Photo ...$photos): void` (never throws). Its own port and
  words, although it resembles `HeaderImages` (ADR-0046 d.2). `ListingRepository` gains D2's two methods.

## Application layer

| Command | Handler |
|---|---|
| `AddListingPhoto(listingId, sellerId, uploadedFile)` | ids → `keep()` → `holdSteady`(`getLocked`, `addPhoto`, `savePhotos`); D3's catch |
| `RemoveListingPhoto(listingId, sellerId, key)` | `holdSteady`(`getLocked`, `removePhoto`, `savePhotos` if removed) → discard |
| `MakeListingPhotoCover(listingId, sellerId, key)` | `holdSteady`(`getLocked`, `makeCover`, `savePhotos`) |
| `RemoveListingPhotoAsModerator(listingId, key)` | as remove, without a seller |
| `DeleteListing` (existing) | `get()` → `getLocked()`; the closure returns the photos; discard after commit |

Idempotency: remove and make cover are; add is not (a double click adds twice, see the failure contract).

## Infrastructure layer

- **Persistence:** `ListingPhotosType` (`listing_photos`), mapping, migration, `getLocked()`, `savePhotos()`, the three reads.
- **Media:** `Infrastructure/Listing/Media/ListingPhotoFiles` implements `PhotoFiles` and `MediaReferences`.
- **HTTP:** a new `ListingPhotoController` (`SellController` has 530 lines), `ListingPhotoFormType`, one action on
  `ListingAdminController`, two lines in `SellController` for the `add-photos` flash.
- **DI:** the port's alias; the limiter; `PhotoFiles` into `ListingPersonalData`.
- **Test doubles** that implement `ListingRepository` (`ObservedListingRepository`, `StaleReadListingRepository`) change with the port.

## Interface boundary & input contract

| Route | Accepts | Answers |
|---|---|---|
| `POST /sell/drafts/{id}/photos` (`app_sell_photo_add`) | `listing_photo_form[file, _token]`, `accept="image/jpeg,image/png,image/webp"` | 303 · 404 |
| `POST /sell/drafts/{id}/photos/{key}/remove` (`app_sell_photo_remove`) | `_token` | 303 · 403 · 404 |
| `POST /sell/drafts/{id}/photos/{key}/cover` (`app_sell_photo_cover`) | `_token` | 303 · 403 · 404 |
| `POST /admin/listings/{id}/photos/{key}/remove` (`admin_listing_photo_remove`) | `_token` | 303 · 403 · 404 |
| `GET /media/listings/{key}-{large\|thumb}.webp` | nginx only | 200 · 404 |

`security.yaml` needs no change: `^/sell(/|$)` and `^/admin(/|$)` cover them. The seller id comes only from the session.

## Data & migrations

`ALTER TABLE listing_listing ADD photos JSONB DEFAULT '[]' NOT NULL`, the default declared in the mapping too. A constant default
does not rewrite the table in PostgreSQL 16. No index: only the sweep reads across rows. **Migrate before or with the code**; the
previous image runs after it. Rolling the migration back drops every reference, and the sweep then refuses to run (M-5).

## Operations

- **Before 5d:** 5c is on production since 2026-12-26 and the owner confirmed its hand checks. The volume, `gd` and the limits
  come from there.
- **Traefik (Q3).** Its configuration is not in this repository. Recent versions stop reading a request after **60 s**
  (assumption, check the version on the box); 10 MB takes that long at about 1.4 Mbit/s. Test AC-26, then set
  `respondingTimeouts.readTimeout` on the shared `websecure` entry point. It also applies to samolit.com.
- **Disk: 85 % used on 2026-12-26** (`/health/ready`; `low` from 90 %). **Make room before the deploy.** Record `df -h` and `du -sh` of the volume at deploy. Estimate: 5 photos ≈ 2 MB per listing, so
  10,000 full listings ≈ 20 GB, **and every `media.dump` on the box doubles it**. The `"disk":{"low":true` monitor must exist first.
- **Rehearsal step 5b** in docs/infrastructure.md checks `articles/` only (lines 1423–1426): add the `listings/` keys.
- `deploy.yml`, nginx, `php.ini` and the Dockerfile do not change.

## Test plan

- **Domain unit:** AC-1 to AC-3.
- **Application/integration:** handlers with a recording `PhotoFiles` and repository for the order of calls (AC-18, AC-22);
  `getLocked()` with a loaded, then changed, then deleted row (AC-20); AC-21 with one writer loaded before the other commits.
- **Functional:** AC-4 to AC-17, `ClearsMediaDir`, `ClearsRateLimiters`, small `BuildsImages` files. The limit is used up through
  `limiter.listing_photo_upload`, not by 100 uploads.
- **By hand:** AC-19's parallel uploads (DAMA has one connection, so the suite cannot race for real), JavaScript off, a phone.
- **Mutations:** (a) `find()` without the lock mode; (b) without `lockRow()`; (c) `save()` instead of `savePhotos()`; (d) discard
  inside the closure; (e) no discard on refusal; (f) `keep()` inside `holdSteady()`; (g) `>` for `>=` at 5; (h) limiter before the
  full check; (i) limiter keyed by IP; (j) erasure rows first; (k) `FOR UPDATE` dropped in erasure; (l) sweep query filtered by
  status; (m) relative `og:image`; (n) L-6 after the cap; (o) delete keeps the files; (p) `photos->1` for the
  cover; (q) hits limited to listings with photos.

## Risks / open questions

1. A photo of a withdrawn or taken-down listing stays public to whoever has the URL (settled). A moderator must remove the photo too.
2. Strangers' bytes now reach GD. Limits, decoding only sniffed JPEG, PNG or WebP, and storing only our own output are the defence;
   keep the PHP image patched.
3. No scheduled backup exists, and originals are not kept.

Owner questions. The plan was approved on 2026-12-26 with these defaults:

- **Q1.** 100 photos per member per 24 hours? Default: yes. A shop with 50 listings would need three days.
- **Q2.** An admin removes a photo without a record and without telling the seller? Default: yes, as with "Delete listing".
- **Q3.** May Traefik's read timeout be raised to 180 s on the proxy shared with samolit.com, if AC-26 fails? Default: yes.

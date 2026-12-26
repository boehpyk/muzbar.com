# Feature Spec: place-photos

> The *what & why*. Disposable: it dies once the feature ships. Must not contradict the
> [Constitution](../../../constitution.md) or an accepted ADR.

- **Feature:** `place-photos`, Phase 3 item **5f**: up to ten photos on a shop, studio or rehearsal space, managed by its owner.
- **Bounded context(s):** **`Directory`** only (the aggregate `ServiceProvider` gains its photos). It reuses
  `Infrastructure/Media` unchanged and shares two templates and one upload limiter with the listing pages.
- **Related PRD items:** US-3 (business profile). Photos are owner decisions of 2026-12-25 ([roadmap](../../../roadmap.md),
  *Images*); **settled, not reopened here**.
- **Governing ADRs:** [0036](../../../adr/0036-directory-context-service-provider-copied-lifecycle-geopoint-two-doubles-tick-guarded-by-version.md),
  [0037](../../../adr/0037-rooms-parts-of-service-provider-inner-entity-jsonb-guarded-by-version.md),
  [0038](../../../adr/0038-directory-map-osm-raster-tiles-through-an-nginx-cache-places-is-the-component.md),
  [0042](../../../adr/0042-moderation-a-roles-act-beside-ownerships-a-taken-down-state-a-moderator-never-makes-anything-public.md),
  [0044](../../../adr/0044-erasure-identity-orchestrates-each-context-deletes-what-it-holds-the-account-row-last.md),
  [0046](../../../adr/0046-images-files-in-a-volume-behind-a-port-per-context-processed-by-gd-in-the-request.md),
  [0047](../../../adr/0047-listing-photos-values-on-the-listing-changed-under-a-row-lock-erasure-deletes-files-first.md).
  **No new ADR**: dated amendments only (plan D12).
- **Status:** Approved by the owner 2026-12-26, with the recommended answers to Q1 to Q4.
  **Closed 2026-12-26**: merged as #78 (`b0367f2`), deployed the same day, checked on the box by the owner
- **Date:** 2026-12-26

> **What this teaches.** The same feature a second time, with a different guard. A listing has no `version`, so its photos
> needed a row lock. A place has had one since its first slice, so its photos need nothing new. *Where* the row is
> read (after the slow work, not before it) decides whether an optimistic lock is kind or cruel to its user.

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Photo** | One picture of the place: a key and the size of its large file. It never changes | Listing's `Photo` (a copy, not the same type); a photo **of a room** (does not exist) |
| **Photos** | The place's ordered photos, 0 to 10 | |
| **Cover** | The first photo. A position, not a flag | |
| **Make cover** | Move a photo to the first place; the others keep their order | ordering in general (5h) |
| **Discard** | Delete a photo's two files | *remove*, which changes the place |
| **Conflict** | Another save of the same place landed between this request's load and its save (D-13) | a form left open for minutes: that is not detected, by design |

Code says *service provider*, pages and URLs say *place* (ADR-0036 d.2).

## User story

As a **studio or shop owner**, I want **to add photos of my place, choose the cover and remove photos**, so that musicians
see where they would play. As a **musician**, I want **to see them in the list and on the place's page**. As the **admin**,
I want **to delete a single photo that should not be on the site**.

## In scope

- A **Photos** section on `/my-places/{id}/edit`: add one, remove, make cover. Its own forms and routes.
- The gallery on `/places/{id}`, and the cover as `og:image`.
- The cover on every card of `/places`, with a placeholder when there is none, and on "Your places".
- Removing a photo on `/admin/places/{id}`.
- Uploads count towards the same daily limit per member as listing photos.
- Files deleted with the photo and with the account; the sweep covers the new directory.

## Non-goals (explicit, hold the line)

- **Room photos**, cropping, captions, alt text typed by the owner, photos in emails, photos from the old site.
- **Several files at once** (5g), **drag ordering** and "move earlier/later" (5h). Nothing is built for them.
- **No picture on the map**: pins stay dots and no popup is added. A pin selects its card, which has the cover.
- No photo field on `/my-places/new`: a place gets an id first, then its photos, as with rooms.
- No "Add photos" prompt after publishing. The "Your places" page links to the edit page.
- No admin "delete place" (it does not exist today). No reason, notice or record when an admin removes a photo.
- No covers on the admin list. No lightbox or carousel script. No protection against the same picture uploaded twice.
- No automatic retry of a conflicting write (plan D2).

## Invariants (series **D**, continuing after D-25)

| # | Rule | Kept by |
|---|---|---|
| **D-26** | A place has an ordered list of at most **10** photos with distinct keys; the first is the cover | `Photos`; the `version` makes the count true (D-13), with no overshoot |
| **D-27** | The owner adds, removes and re-covers photos in **every** status, `TakenDown` too. This changes the photos and **nothing else**: not status, `publishedAt`, `takenDownAt`, rooms or a field. `publish()` stays gate-free. A change that changes nothing writes nothing | `ServiceProvider` |
| **D-28** | A moderator may remove any photo in every status, and can neither add nor reorder | `ServiceProvider` (no other method exists) |
| **D-29** | A row never names files that a request has discarded | the `version`, plus the order in plan D3 |

D-2 (ownership first), D-10 and D-12 (public reads), D-13 (no save over a stale load) and M-1 to M-6 (5c) apply unchanged.

## Acceptance criteria (the Definition of Done checklist)

Fixture: **Ann** owns place **P**; **Bob** is another member; **Ada** has `ROLE_ADMIN`. "States" means draft, published,
withdrawn, taken down.

### Domain (unit)

- [ ] **AC-1 (`Photo`)** accepts a 32-character lower-case hex key with width and height ≥ 1; refuses 31 or 33 characters,
      upper case, `../x`, a trailing newline, width 0, height 0.
- [ ] **AC-2 (`Photos`, D-26)** adding appends; the 11th is `TooManyPhotos` and the list is unchanged; a repeated key is refused,
      and not as a `\DomainException`. Removing the first makes the second the cover. Making the 4th of 5 the cover gives
      `4,1,2,3,5`; on the current cover it returns **the same object**; an unknown key is `PhotoNotFound`.
- [ ] **AC-3 (`ServiceProvider`, D-27, D-28)** in all four states Ann's three operations work and every other property stays
      equal, rooms included. Bob gets `NotTheOwner` on each **before** any other refusal. `removePhotoAsModerator()` works in all four.
      `revise()`, `publish()`, `withdraw()`, `takeDown()`, `reinstate()` and the three room methods keep the photos.

### The owner's page

- [ ] **AC-4 (add)** a JPEG gives 303 to `/my-places/{id}/edit`, the flash *Photo added.*, two files under `places/`, and the photo
      last in the list. Works in all four states; public at once on a published place.
- [ ] **AC-5 (refused, nothing changes)** each gives 303 to the edit page with this error flash, an unchanged row (the
      `version` too) and **no file left behind**:

      | Case | Flash |
      |---|---|
      | no file | *Choose a photo.* |
      | text file, SVG, GIF, animated WebP, unreadable | *Use a JPEG, PNG or WebP photo. Animated pictures are not supported.* |
      | over 10 MB, or a POST over 12 MB that PHP delivers empty | contains *too large*; never a CSRF message |
      | over 25 megapixels | *The photo has too many pixels. Use one of at most 25 megapixels.* |
      | 10 photos already | *A place can have at most 10 photos. Remove one first.* |
      | bad CSRF token | the form's own CSRF message |
      | limit reached | *You have added a lot of photos in the last 24 hours. Please try again later.* |

- [ ] **AC-6 (remove, make cover)** each 303 with a flash (*Photo removed.*, *Cover changed.*). Remove deletes both files; repeating it is
      the same success and leaves the `version` alone. Make cover changes the order only and touches no file; on a photo that has gone:
      *That photo is no longer there.* The cover has no "Make cover" button; a forged request for it succeeds and leaves the `version` alone.
- [ ] **AC-7 (wall)** on all three routes: anonymous → `/login`; Bob → **the same 404 as an unknown id**, before the upload form's token is
      judged; a malformed id → 404; GET → 405; a bad token on remove or make cover → 403 for every id. No GET writes a row or a file.
- [ ] **AC-8 (limit)** listing and place uploads of one member share **100 per 24 hours**: with 99 used on listings, one place
      upload is accepted and the next is refused before any decoding, on both pages. Another member is not affected. **No token is spent** by a
      404, a bad CSRF token, a missing or oversized file, or a full place. Remove and make cover have no limit.
- [ ] **AC-9 (the place form is untouched)** saving the place form (also "Save and publish", a 422 and a 409) keeps the photos and still
      shows the Photos section; the photo routes keep every field, tick and room.
- [ ] **AC-10 (accessible, no JavaScript)** everything works with JavaScript off, and no script is added. The file input has a visible label and
      its limits as described-by help; each button names its photo (*Remove photo 2*, *Make photo 2 the cover*); images carry
      the alt text of AC-12; the flash is above the section on the reloaded page (no `#` fragment jumps past it).
- [ ] **AC-11 ("Your places", new place)** a row with photos shows the cover's thumbnail with `alt=""`, `width`, `height` and
      `loading="lazy"`; a row without has no `<img>`. `/my-places/new` has no upload form and says to save the place first.

### Public pages

- [ ] **AC-12 (gallery)** inside `article.place`: the cover is the large file, not lazy; each other photo is a lazy thumbnail linking
      to its large file. Alt text is `Photo {n} of {total}: {name}`, escaped (a name with `"><script>` stays text). All have `width` and `height`.
      Without photos there is no gallery markup.
- [ ] **AC-13 (`og:image`)** the cover's **absolute** URL with width, height and alt = the name. Without photos none of the four tags exist.
- [ ] **AC-14 (`/places`)** each card with photos shows its cover's thumbnail inside the title link, with `alt=""`, `width`, `height`,
      `loading="lazy"`; a card without shows a placeholder of the same size hidden from screen readers and no `<img>`. "Make cover"
      and removing the first photo change it on the next request. Same with and without JavaScript, after a map move, on page 2.
      A pin's title is still exactly the place's name. `places_map_controller.js` is **unchanged**.
- [ ] **AC-15 (budgets and privacy)** `/places`, `/places/{id}`, `/my-places`, the edit page and `/admin/places/{id}` run **1 place
      statement each, as before**. Public reads still never name `owner_id`. The same `/places` requests give the same places, order and total
      whether or not places have photos. Draft, withdrawn and taken-down places stay the same 404, and no public page contains their photo URLs.
- [ ] **AC-16 (`/places` cost)** with 10 000 places of 10 photos each, the exact `/places` statement stays under ADR-0038's **20 ms**
      on the dev box and its plan writes **no temp blocks** (measured by hand, recorded in ADR-0038).

### Moderation and erasure

- [ ] **AC-17 (admin)** `/admin/places/{id}` shows the photos in every state. Ada removes one: 303, row and both files gone, status and `taken_down_at`
      unchanged, the next photo becomes the cover. Repeated: same success. Bob → 403, anonymous → `/login`, bad token → 403, unknown id → 404.
      There is no admin route to add or reorder. Take-down keeps the files, and the page says so.
- [ ] **AC-18 (erasure)** erasing Ann deletes the files of all her places, in every state, and none of Bob's. The files go **before** the rows: with
      a database failure after the files, the rows are still there and running it again finishes.

### Concurrency and files

- [ ] **AC-19 (conflict on add)** another save of P landing between this upload's load and its save: 303, the flash *This place was changed at the same
      moment. Check the photos below and add yours again if it is missing.*, nothing of the other save lost, **nothing logged at `error`**,
      never a 500. The upload's two files stay for the sweep. With 9 photos and two uploads in that window, P ends with exactly 10.
- [ ] **AC-20 (conflict on the others)** remove, make cover and admin removal in the same window: 303 with an error flash, row unchanged and
      **no file deleted**. An admin's take-down overtaken by an upload gives the existing *changed at the same moment* flash, and the
      upload stays. A place form save overtaken by a photo write gives the existing 409 with the typed input intact.
- [ ] **AC-21 (a slow upload conflicts with nothing)** a place form saved, a room added or a take-down made **while the picture is being
      decoded** all survive, and so does the photo: the place is loaded after the files are stored (recorded order: files → load → save).
- [ ] **AC-22 (files)** a place that filled up or was erased while the picture was decoded: "at most 10" flash or 404, and the new files are gone. A
      repository that fails for any other reason leaves the row unchanged and at most two orphans. Files are discarded only after the
      save has returned. With an undeletable file, remove still succeeds and logs one warning.
- [ ] **AC-23 (sweep)** `muzbar:media:sweep` reports `places` beside `articles` and `listings`, keeps the files of places in all four states
      whatever their age, and deletes an unreferenced one older than 7 days.
- [ ] **AC-24 (schema)** `photos` is `jsonb NOT NULL DEFAULT '[]'`; `make migration.make` is empty afterwards; an `INSERT` that does not
      name the column works; a malformed stored photo refuses to load, naming the type. A photo write raises the `version` by exactly 1.
- [ ] **AC-25** the listing pages look and behave as before: the listing photo tests pass with nothing changed but renamed CSS classes and the
      limiter's name. `DirectoryIsolationTest` and `MediaIsolationTest` green, Deptrac clean, `make check` green twice in a row and in CI.

### On the box

- [ ] **AC-26** listing-photos is deployed first or together, with its own open checks done (disk, benchmark, Traefik). Free space and the size of `media`
      are recorded before and after. A photo is added to a real place and **kept**; the restore rehearsal counts `places/` files too.

## Failure contract

| Condition | Expected behaviour |
|---|---|
| Any refusal of AC-5 | 303 + error flash, nothing stored, not logged |
| POST over nginx's 16 MB | nginx's own 413 page; nothing reaches PHP. The help text names 10 MB |
| Session expired while the page was open | `/login`; the file must be chosen again |
| Volume missing, read-only or full while writing | 500, `error` to Sentry, place unchanged, partial files removed |
| Place filled up or was erased while the picture was processed | "at most 10" flash, or 404. The new files are discarded at once |
| Conflict on add | Flash of AC-19. Two orphans, swept after 7 days: the exception does not always prove that nothing was committed (plan D3) |
| Conflict on remove, make cover, admin removal | Error flash, nothing written, no file touched; the person tries again |
| Take-down racing an upload | One of the two is told to try again. A photo added after a take-down is on a page nobody can see |
| Double click on "Add photo" | Two photos (the owner removes one), or one photo and the conflict flash |
| Double click on "Remove" | Sequential: same success. Overlapping: one success, one conflict flash |
| Crash after the files, before the commit; or the commit itself fails | Place unchanged, or changed if the commit had reached the database; never a row without files |
| Crash after removing a photo, before discarding | Photo gone from the page; files reachable by URL until swept |
| File cannot be deleted | Request succeeds, one `warning`; swept later |
| Owner adds the same photo again after an admin removed it | Accepted. The admin's stronger tool is "Take down" |
| Unsaved text in the place form when a photo is added | Lost, as with any other button; the section says to save first |
| Crash in the middle of an erasure | Some places show missing pictures until the admin runs it again, which finishes |
| Sweep finds no place photo at all but an old orphan in `places/` | Deletes nothing **anywhere**, `critical` → Sentry daily (M-5). One place photo ends it |
| A stored photo is malformed | Pages that show the place fail (500), `/places` included, and the sweep stops: our fault, never a silent loss |

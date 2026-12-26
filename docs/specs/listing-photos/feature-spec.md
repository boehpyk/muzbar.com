# Feature Spec: listing-photos (with search-thumbnails)

> The *what & why*. Disposable: it dies once the feature ships. Must not contradict the
> [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `listing-photos`, Phase 3 item **5d**: up to five photos on a listing, managed by its seller.
- **Bounded context(s):** **`Listing`** (the aggregate `Listing` gains its photos). It reuses 5c's
  `Infrastructure/Media`, which does not change. **`Search`** (read-only) gains the cover on a hit: roadmap item **5e**,
  merged into this slice by the owner on 2026-12-26. No Catalog, Directory, Identity or Notification change.
- **Related PRD items:** none. Owner decisions of 2026-12-25 ([roadmap](../../roadmap.md), *Images*);
  **settled, not reopened here**.
- **Governing ADRs:** [0046](../../adr/0046-images-files-in-a-volume-behind-a-port-per-context-processed-by-gd-in-the-request.md),
  [0009](../../adr/0009-email-verification-tokens-modelled-in-the-domain.md) (order of two writes),
  [0017](../../adr/0017-attribute-schema-attributes-and-options-as-separate-aggregates.md) (part or aggregate),
  [0019](../../adr/0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md),
  [0037](../../adr/0037-rooms-parts-of-service-provider-inner-entity-jsonb-guarded-by-version.md),
  [0042](../../adr/0042-moderation-a-roles-act-beside-ownerships-a-taken-down-state-a-moderator-never-makes-anything-public.md),
  [0044](../../adr/0044-erasure-identity-orchestrates-each-context-deletes-what-it-holds-the-account-row-last.md),
  and **ADR-0047** (new, task T0).
- **Status:** Approved by the owner 2026-12-26, with `/browse` covers added; Q1 to Q3 stand at their defaults
- **Date:** 2026-12-26

> **What this teaches.** (1) A third way to protect one row: rooms use a `version`, reminders a compare-and-set,
> photos a row lock, because an upload should queue behind another, not be refused. (2) A lock protects only what
> is read *after* it: an ORM's identity map can hand you the old copy under a perfectly good lock. (3) One rule,
> two answers: normally files go after the row, but an erasure deletes files first.

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Photo** | One picture of the gear on a listing: a key and the size of its large file. It never changes | `HeaderImage` (Editorial's, with alt text); the *files* |
| **Photos** | The listing's ordered photos, 0 to 5 | a gallery (that is the page's word) |
| **Cover** | The first photo. A position, not a flag | a separate field |
| **Make cover** | Move a photo to the first place; the others keep their order | ordering in general (5h) |
| **Discard** | Delete a photo's two files | *remove*, which changes the listing |
| **Seller / moderator** | Who acts: ownership, checked by the aggregate / the admin role, checked at the door | |

## User story

As a **seller**, I want **to add photos of my gear, choose the cover and remove photos**, so that buyers see what
they would buy. As a **buyer**, I want **to look at them on the listing page**. As the **admin**, I want **to
delete a single photo that should not be on the site** without removing the whole listing.

## In scope

- A **Photos** section on `/sell/drafts/{id}/edit`: add one, remove, make cover. Its own forms and routes.
- The gallery on `/listings/{id}`, and the cover as `og:image`.
- The cover on "Your listings".
- The cover on every `/browse` result, and a placeholder when a listing has none.
- An "Add photos" link after publishing a listing that has none.
- Removing a photo on `/admin/listings/{id}`.
- A limit of uploads per user.
- Files deleted with the photo, the listing and the account; the sweep covers the new directory.

## Non-goals (explicit, hold the line)

- **Place photos** (5f),
  **several files at once** (5g), **drag ordering** and "move earlier/later" (5h). Plan D13 says why nothing
  here blocks them. No code or abstraction is written for them.
- No cropping, captions, or alt text typed by the seller. No photos in emails, alerts, or on `/articles`.
- No photos from the old site. No lightbox or carousel script.
- No photo field on `/sell`: a listing gets an id first, then its photos (5c's D3).
- No reason, notice or record when an admin removes a photo (Q2).
- No protection against the same picture uploaded twice.

## Invariants (series **L**, continuing)

| # | Rule | Kept by |
|---|---|---|
| **L-39** | A listing has an ordered list of at most **5** photos with distinct keys; the first is the cover | `Photos`; the row lock makes the count true |
| **L-40** | The seller adds, removes and re-covers photos in **every** status. This changes the photos and **nothing else**: not status, `publishedAt`, `expiresAt`, the reminder mark, values or search text. It runs no publish gate (L-13) and records no event | `Listing` |
| **L-41** | A moderator may remove any photo in every status, and can neither add nor reorder | `Listing` (no other method exists) |
| **L-42** | A row never names files that a request has discarded | plan D2, D3 |

| **S-23** | A hit's cover is the listing's first photo now, or none. It never filters, orders or counts, and it comes only with a row the one matching fragment returned | `PostgresSearch`, plan D14 |

M-1 to M-6 (5c) apply unchanged.

## Acceptance criteria

Fixture: **Ann** sells listing **L**; **Bob** is another member; **Ada** has `ROLE_ADMIN`. "States" means draft,
published live, published expired, withdrawn, taken down.

### Domain (unit)

- [ ] **AC-1 (`Photo`)** accepts a 32-character lower-case hex key with width and height ≥ 1; refuses 31 or 33
      characters, upper case, `../x`, a trailing newline, width 0.
- [ ] **AC-2 (`Photos`, L-39)** adding appends; the 6th is `TooManyPhotos` and the list is unchanged; a repeated
      key is refused. Removing the first makes the second the cover. Making the 4th of 5 the cover gives
      `4,1,2,3,5`; on the current cover it is a no-op; an unknown key is `PhotoNotFound`. Removing an unknown key
      changes nothing and returns null.
- [ ] **AC-3 (`Listing`, L-40, L-41)** in all five states Ann's three operations work and every other property
      stays equal, `releaseEvents()` is empty, and a published listing missing a required detail still accepts
      them. Bob gets `NotTheSeller` on each, **before** any other refusal. `removePhotoAsModerator()` works in
      all five. `revise()`, `publish()`, `renew()`, `withdraw()`, `takeDown()` and `reinstate()` keep the photos.

### The seller's page

- [ ] **AC-4 (add)** a JPEG gives 303 to the edit page, the flash *Photo added.*, two files under `listings/`, and
      the photo last in the list. Works in all five states; public at once on a live listing.
- [ ] **AC-5 (refused, nothing changes)** each gives 303 to the edit page with this error flash, an unchanged
      row and **no file left behind**:

      | Case | Flash |
      |---|---|
      | no file | *Choose a photo.* |
      | text file, SVG, GIF, animated WebP, unreadable | *Use a JPEG, PNG or WebP photo. Animated pictures are not supported.* |
      | over 10 MB, or a POST over 12 MB that PHP delivers empty | contains *too large*; never a CSRF message |
      | over 25 megapixels | *The photo has too many pixels. Use one of at most 25 megapixels.* |
      | 5 photos already | *A listing can have at most 5 photos. Remove one first.* |
      | bad CSRF token | the form's own CSRF message |
      | limit reached | *You have added a lot of photos in the last 24 hours. Please try again later.* |

- [ ] **AC-6 (remove, make cover)** each 303 with a flash. Remove deletes both files; repeating it is the same
      success. Make cover changes the order only and touches no file; on a photo that has gone: *That photo is no
      longer there.* The cover has no "Make cover" button.
- [ ] **AC-7 (wall)** on all three routes: anonymous → `/login`; Bob → **the same 404 as an unknown id**, before the
      token of the upload form is judged; a malformed id → 404; GET → 405; a bad token on remove or make cover →
      403 for every id. No GET writes a row or a file.
- [ ] **AC-8 (limit)** the 101st accepted attempt by one user within 24 hours is refused before any decoding.
      Another user is not affected. **No token is spent** by a 404, a bad CSRF token, a missing or oversized file,
      or a full listing. Remove and make cover have no limit.
- [ ] **AC-9 (the main form is untouched)** saving the listing form (also "Save and publish" and a 422) keeps the
      photos; the photo routes keep title, details and location. `ListingFormIsolationTest` is green
      **unchanged**: the Live Component still writes nothing and has no file input.
- [ ] **AC-10 (accessible, no JavaScript)** everything works with JavaScript off. The file input has a visible
      label and its limits as described-by help; each button names its photo (*Remove photo 2*, *Make photo 2 the
      cover*); images carry the alt text of AC-13; the flash is above the section on the reloaded page.
- [ ] **AC-11 (after publishing)** publishing a listing **without** photos, from `/sell` or from the edit page,
      shows *Add photos* on the public page once, linking to the edit page. With photos: no link. Reloading, and
      any other visitor: no link. Publishing never requires a photo.
- [ ] **AC-12 ("Your listings")** a row with photos shows the cover's thumbnail with `alt=""` (the title is next
      to it), `width`, `height`, `loading="lazy"`; a row without has no `<img>`. Still **2** statements.

### The public page

- [ ] **AC-13 (gallery)** the cover is the large file, not lazy. Each other photo is a thumbnail, lazy, linking
      to its large file. Alt text is `Photo {n} of {total}: {title}`, escaped (a title with `"><script>` stays
      text). All have `width` and `height`; no layout shift in Chromium (hand check). Without photos there is
      no gallery markup. `article.listing` stays byte-identical for every viewer.
- [ ] **AC-14 (`og:image`)** the cover's **absolute** URL on the request's scheme and host, with width, height and
      alt = the title. Without photos none of the four tags exist.
- [ ] **AC-15 (budgets and privacy)** the public page, the edit page (≤ 5, or 6 with Model suggestions), the morph
      and the admin page (≤ 2) run **as many statements as before**. The public read still never selects
      `seller_id`. Expired, withdrawn, taken-down and draft listings stay the same 404, and no public page
      contains their photo URLs.

### Browse (`/browse`)

- [ ] **AC-28 (cover, S-23)** each result with photos shows its cover's thumbnail inside the title link, with `alt=""`,
      `width`, `height` and `loading="lazy"`; a result without photos shows a placeholder hidden from screen readers and
      no `<img>`. "Make cover" and removing the first photo change the picture on the next request. Same with and without
      JavaScript, after a filter swap, on page 2 and in a similar-titles result.
- [ ] **AC-29 (the search itself is unchanged)** the same requests give the same hits, order, total and facet counts whether
      or not listings have photos, with the **same number of statements**. Drafts, withdrawn, expired and taken-down listings
      stay absent, photos included. No Search read selects `seller_id`; `SearchIsolationTest` is green. Alert mails have no picture.

### Moderation, deletion, erasure

- [ ] **AC-16 (admin)** `/admin/listings/{id}` shows the photos in every status. Ada removes one: 303, row and both
      files gone, status and `taken_down_at` unchanged, the next photo becomes the cover. Repeated: same success.
      Bob → 403, anonymous → `/login`, bad token → 403, unknown id → 404. There is no admin route to add or reorder.
- [ ] **AC-17 (delete listing)** deleting L in any status deletes all its files; a wrong confirmation deletes none.
- [ ] **AC-18 (erasure)** erasing Ann deletes the files of all her listings and none of Bob's. The files are
      deleted **before** the rows: with a database failure after the files, running it again finishes.

### Concurrency and files

- [ ] **AC-19 (no lost photo, L-39)** with 4 photos and two uploads that both passed the first check, one succeeds,
      the other gets the "at most 5" flash and its files are gone. With 3, both succeed. Hand check on dev: 10
      parallel uploads to an empty listing give **exactly 5 photos and 10 files**.
- [ ] **AC-20 (fresh under the lock)** a listing already loaded in this EntityManager, whose row then changed
      elsewhere, is read fresh by `getLocked()`; if the row was **deleted**, it throws `ListingNotFound`.
- [ ] **AC-21 (other writers, L-42)** a photo committed between the load and the save of a revise, publish, renew,
      withdraw, take-down, reinstate or reminder survives it, in both directions: the photo write reverts none of
      their columns or values.
- [ ] **AC-22 (order, M-4)** the row is not locked while the picture is decoded (recorded order: store → lock →
      save). With a repository that throws on save, L is unchanged and at most two orphans remain. Files are
      discarded only after the transaction has committed. With an undeletable file, remove still succeeds and logs
      one warning.
- [ ] **AC-23 (sweep)** `muzbar:media:sweep` reports `listings` beside `articles`, keeps the files of listings in
      all five states whatever their age, and deletes an unreferenced one older than 7 days.
- [ ] **AC-24 (schema)** `photos` is `jsonb NOT NULL DEFAULT '[]'`; `make migration.make` is empty afterwards; an
      `INSERT` that does not name the column works. A photo-only write does not touch `search_listing_text`.
- [ ] **AC-25** `ListingIsolationTest` and `MediaIsolationTest` green, Deptrac clean, `make check` green twice in a
      row and in CI.

### On the box

- [ ] **AC-26 (slow uploads)** a 10 MB file sent at 1 Mbit/s (`curl --limit-rate 125k`, about 80 s) reaches the
      application. If Traefik cuts it, its read timeout is raised first (Q3).
- [ ] **AC-30 (search budget)** the benchmark is re-run on the box with the branch image and seeded photos: every gating
      scenario has **p95 < 200 ms at 10 requests/s**, 0 failed, 0 dropped, 100 % checks (ADR-0026). **Gates the deploy.**
- [ ] **AC-27 (disk and backup)** free space and size of `media` are recorded in the runbook at deploy; the restore
      rehearsal checks listing photos as well as article pictures.

## Failure contract

| Condition | Expected behaviour |
|---|---|
| Any refusal of AC-5 | 303 + error flash, nothing stored, not logged |
| POST over nginx's 16 MB (dev: 32) | nginx's own 413 page; nothing reaches PHP. The help text names 10 MB |
| Connection slower than the proxy's timeout | The proxy cuts it; nothing stored (AC-26) |
| Session expired while the page was open | `/login`; the file must be chosen again |
| Volume missing, read-only or full while writing | 500, `error` to Sentry, listing unchanged, partial files removed |
| Listing filled up, deleted or erased while the picture was being processed | "at most 5" flash, or 404. The new files are discarded at once |
| Crash after the files, before the commit; or the commit itself fails | Listing unchanged; two orphans, swept after 7 days |
| Crash after removing a photo, before discarding | Photo gone from the page; files swept after 7 days, reachable by URL until then |
| File cannot be deleted | Request succeeds, one `warning`; swept later |
| Double click on "Add photo" | The photo is there twice; the seller removes one |
| Remove of a photo another tab removed | Success, nothing to do |
| Seller adds the same photo again after an admin removed it | Accepted. The admin's stronger tool is "Take down" |
| Seller edits text while uploading in another tab | Both survive (AC-21) |
| Unsaved text in the listing form when a photo is added | Lost, as with any other button; the section says to save first |
| Crash in the middle of an erasure | Some listings show missing pictures until the admin runs it again, which finishes |
| Sweep finds no listing photo at all but old files in `listings/` | Deletes nothing anywhere, `critical` → Sentry (M-5) |
| A listing row's photo data is malformed | It refuses to load (500), and the sweep stops: our fault, never a silent loss |

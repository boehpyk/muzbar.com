# Task List: listing-photos

> One commit each on `feature/listing-photos`, reviewable in under five minutes, `make check` before each.
> The agent is in brackets. Hold the deploy until T27.

- [x] T0 [domain-modeler, owner reviews]: **ADR-0047** (`/adr`, name in plan D12): photos as values in `jsonb`, the row lock on a fresh
      read, one-column write, erasure deletes files first, moderator removal unrecorded. Dated amendments: 0019, 0042, 0044, 0046.

## Domain [domain-modeler]
- [x] T1: `Photo`, `InvalidPhoto`.
- [x] T2: `Photos`, `TooManyPhotos`, `PhotoNotFound` (L-39).
- [x] T3: `Listing`: `addPhoto()`, `removePhoto()`, `makeCover()`, `removePhotoAsModerator()`, `photos()`; class docblock L-39 to L-42.
      **Lands together with T7**: an unmapped property would be uninitialised on every loaded listing.
- [x] T4: port `PhotoFiles`.

## Persistence [symfony-dev]
- [x] T5: `ListingPhotosType` and its registration.
- [x] T6: migration, default kept.
- [x] T7: mapping (with T3); `make migration.make` empty afterwards (AC-24).
- [x] T8: port methods `getLocked()` and `savePhotos()` **with** their adapter and the two test doubles; `lockRow()` takes a `ListingId`.

## Application [domain-modeler]
- [x] T9: `ListingPhotoFiles` as `PhotoFiles` with its alias [symfony-dev], first, so that no handler lacks its adapter.
- [x] T10: `AddListingPhoto` and handler; the order and the catch explained at the call site (plan D3).
- [x] T11: `RemoveListingPhoto`, `MakeListingPhotoCover` and handlers.
- [x] T12: `RemoveListingPhotoAsModerator` and handler.
- [x] T13: `DeleteListingHandler`: `getLocked()`, discard after commit.

## Infrastructure and UI [symfony-dev]
- [x] T14: `ListingPersonalData`: lock, files, rows; the comment names M-4 and says why it is inverted (plan D6).
- [x] T15: `ListingPhotoFiles::keysInUse()` and `directory()` (`MediaReferences`); the `listing_photo()` Twig function.
- [x] T16: `photos` in `DbalSellerDrafts` and `DbalAdminListings`.
- [x] T17: limiter `listing_photo_upload`, with its reasons in the file.
- [x] T18: `ListingPhotoFormType`, `ListingPhotoController`.
- [x] T19: the Photos section on the edit page; cover on "Your listings"; SCSS.
- [x] T20: gallery and `og:image` on the public page; SCSS.
- [x] T21: the `add-photos` flash and link (plan D10).
- [x] T22: photos and the remove action on the admin listing page.

- [x] T22a: Search: `Cover` and `ListingHit::cover()` [domain-modeler]; `l.photos->0` in `PostgresSearch` (plan D14).
- [x] T22b: covers and placeholder in `search/browse.html.twig`; SCSS.
- [x] T22c: the benchmark seeder adds photos, without touching the `mt_rand` stream.

## Tests [qa]
- [x] T23: Domain unit tests (AC-1 to AC-3); handler order, lock and concurrency tests (AC-19 to AC-22).
- [x] T24: seller page, wall and limiter tests (AC-4 to AC-12).
- [x] T25: public, admin, delete, erasure, sweep and schema tests (AC-13 to AC-18, AC-23, AC-24); statement budgets.
- [x] T25a: browse tests (AC-28, AC-29) and the seeder's photos.
- [x] T26: mutations (a) to (q); suite twice; CI-mode run (AC-25).

## Close
- [ ] T27 [owner + devops]: hand checks on dev: ~~10 parallel uploads (AC-19)~~ (done: 5 photos, 10 files), JavaScript off, keyboard and screen reader, a phone photo,
      layout shift.
- [x] T28 [devops]: docs/infrastructure.md: rehearsal step 5b with `listings/` keys, Traefik check, disk figures, files in the erasure runbook.
- [x] T29: docs. Rules: `listing.md` (row lock, one-column write, `getLocked()` traps, L-39 to L-42), `media.md` (replace the "For 5d" bullet;
      refusals discard), `erasure.md` (files first), `moderation.md`, `testing.md` (the limiter count there is out of date),
      `listing-form.md` (why photo routes redirect). Also the roadmap tick and "Images (5f–5i) are next" in CLAUDE.md,
      `search.md` (S-23), `benchmark.md`, `docs/history.md`, `FORboehpyk.md` (the lock that read an old copy; one rule, two answers).
- [x] T30: `/verify` → reviewer PASS, every AC checked.
- [ ] T30a [owner]: benchmark on the box with the branch image (AC-30), following docs/infrastructure.md; log the results.
- [ ] T31 [owner]: free disk space (85 % used); Traefik (AC-26); then migrate and deploy; upload, share and remove a photo on
      production; record disk use; rehearse the backup (AC-27).

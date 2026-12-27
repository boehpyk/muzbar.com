# ADR-0046: Images — files in a volume behind a port per context, processed by GD in the request, swept fail-safe

- **Status:** Accepted
- **Date:** 2026-12-25
- **Established by** the `article-header-image` slice ([spec](../specs/article-header-image/feature-spec.md);
  [plan](../specs/article-header-image/technical-plan.md) D1–D14; owner approved 2026-12-25 with Q1–Q3 at
  their defaults) — Phase 3 item 5c, the base for 5d–5i.
- **Amends** ADR-0032 (a second scheduled job), ADR-0041 (the article's header image) and ADR-0044 (files are
  invisible to its completeness test). **Constitution §3** gains the *File storage* row.

## Context

The site has no pictures. Articles, listings and places will all want them, and the first upload is the first
time a stranger's bytes could reach our disk and be served from our domain. Forces: one box with 8 GB shared
with another site and a CPU-bound `/browse`; one person running it; no Node, no object store; and a file and a
database row **cannot commit together**.

## Decision

1. **Files live in one named volume, `media`**, mounted at `/srv/media`: read-write in `app` and
   `messenger-worker`, read-only in `nginx`, which serves it under `/media/`. PHP never serves a picture, and
   nothing under that path is ever executed.
2. **Each context states its own port in its own words** (Editorial's `HeaderImages`); a thin adapter beside
   that context's other adapters translates to one shared engine, `Infrastructure/Media/MediaStore`. The engine
   knows GD, files and a directory name, and **no context**. A shared mechanism is not a shared domain.
3. **A picture is a value of its aggregate** when it is singular and nothing points at it: `HeaderImage` (key,
   width, height, alt text) in one nullable `jsonb` column, so "complete or absent" holds by construction. The
   JSON keys are frozen, because SQL names `key`.
4. **GD, in the request.** Size, type and pixel count are judged from the bytes **before** decoding (JPEG, PNG
   or WebP, at most 10 MiB and 25 megapixels). The client's file name and MIME type are never read.
5. **Only our own encoder's bytes are stored**: two WebP files, longest side 1600 and 400 px, never enlarged,
   turned upright, with no EXIF, GPS or colour profile. **The original is not kept.**
6. **Every upload gets a new random 128-bit key and a stored file never changes**, so it is cached as `immutable`.
7. **Files are written before the row that names them and deleted after the row stops naming them.** An orphan
   file is harmless and a row without its file is not. This is ADR-0009's ordering rule across two *stores*.
   A change without a new file (the alt text) is a compare-and-set on the key, so it cannot name discarded files.
8. **A daily sweep deletes orphans older than 7 days, and every doubt ends in "delete nothing"**: every owner's
   list of keys is read before the first delete; one that cannot be read, or that is empty while its directory
   has files due, stops the whole run. Unknown names and unclaimed directories are never touched, so a context
   that forgets to register leaks files instead of losing them.
9. **Files are public to whoever knows the URL**, whatever the status of the row that uses them.

## Alternatives

- **Object storage or a CDN.** Another bill and another account for a few gigabytes. The port allows it later.
- **Files in PostgreSQL.** One commit and one backup, but every picture would pass through PHP and swell the dump.
- **An `Images` context, or one port shared by all.** There is no language to own; it would make each aggregate
  hold somebody else's id for a part of itself.
- **Processing in the worker.** The admin would see "processing…", and there would be a half-made state to model
  and clean up. One second of one core does not pay for that.
- **Imagick.** A larger attack surface and its own policy file, for formats we refuse.
- **Keeping the original.** Re-processing would be possible, at the price of GPS data on disk and several times the space.
- **The row first, then the files.** A crash would leave a public page with a broken picture and nothing to repair it from.

## Consequences

- **A database dump alone is no longer a backup.** Dump the database first and the media straight after; the
  runbook has the order and the rehearsal. A wrong delete is final, because the originals are gone.
- **`memory_limit = 256M` is close** for a 25-megapixel PNG (197 MiB measured outside the framework). The
  fallback is a raise inside `MediaStore`, not globally.
- Media shares the disk with PostgreSQL. `/health/ready` reports its use and never gates on it.
- Some link previews (WhatsApp, LinkedIn) may not show a WebP `og:image`. A JPEG can be made later.
- No colour management: a Display P3 photo looks slightly duller.
- `docker compose down -v` deletes the pictures along with the database.
- **5d must** delete files in its `PersonalDataHolder`, add a per-user upload limit (each upload costs about a
  second of CPU and up to 250 MiB) and check Traefik's read timeout.

### Amendment, 2026-12-26 — listing photos: one exception, one addition ([ADR-0047](./0047-listing-photos-values-on-the-listing-changed-under-a-row-lock-erasure-deletes-files-first.md))

1. **Decision 7 has one exception: an erasure deletes the files before the rows** (ADR-0044 decision 3).
2. **A refused write discards the files it has just stored.** A listing can fill up or be deleted while the picture is
   being decoded. A domain refusal proves that nothing was committed; any other failure still cleans up nothing.
3. **Decision 7's compare-and-set is one way to keep a list from naming discarded files.** Photos use a row lock.

### Amendment, 2026-12-26 — pictures inside an article's text ([spec](../specs/article-body-images/feature-spec.md); plan D1, D2)

A **body picture** is named only by the Markdown of a text, so four decisions read differently for it. The owner
approved this on 2026-12-26.

1. **Decision 2: it has no port and no command.** An upload changes no aggregate and nothing inside the hexagon would
   call the port (Constitution §4.3; ADR-0041 decision 6 left Markdown without one for the same reason). `BodyPictures`,
   in Editorial's Infrastructure, uses `MediaStore` directly.
2. **Decision 3: it is a value of no aggregate.** `Article` does not read its own text.
3. **Decision 7 does not apply**: no row names the file, so there is no order to keep.
4. **Decision 8: its directory, `article-body`, is unclaimed on purpose, so the application never deletes a body
   picture (M-6).** The sweep is safe because a key reaches a row seconds after its file and never comes back once
   dropped. Here the key may wait for weeks in an unsaved text, and may return from another article or an undo.
   Deriving the keys from the texts would lose both kinds, for good. The cost is about 0.4 MB per unused picture. A
   picture that must go is deleted by hand (runbook).

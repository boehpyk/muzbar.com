# Feature Spec: article-header-image

> The *what & why*. Disposable: it dies once the feature ships. Must not contradict the
> [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `article-header-image`, Phase 3 item **5c**: the shared image base (storage, processing,
  serving, clean-up, backup) plus its first user, one optional header image on an article.
- **Bounded context(s):** **`Editorial`** (`Article` gains the image). The shared base is
  **Infrastructure only** (`Infrastructure/Media`): it has no language of its own, so it is not a context.
  No Catalog, Listing, Directory, Identity, Search or Notification change.
- **Related PRD items:** none. Owner decisions of 2026-12-25 ([roadmap](../../roadmap.md), *Images*);
  **settled, not reopened here**.
- **Governing ADRs:** [0007](../../adr/0007-persistence-conventions-for-domain-aggregates.md),
  [0009](../../adr/0009-email-verification-tokens-modelled-in-the-domain.md) (order of two writes),
  [0012](../../adr/0012-challenge-retention-and-recurring-background-work.md),
  [0019](../../adr/0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md),
  [0032](../../adr/0032-renewal-reminders-on-scheduler-a-claim-then-mail-in-one-transaction.md),
  [0041](../../adr/0041-editorial-context-one-article-with-a-kind-frozen-first-published-date-and-slug-markdown-in-infrastructure.md),
  [0044](../../adr/0044-erasure-identity-orchestrates-each-context-deletes-what-it-holds-the-account-row-last.md),
  and **ADR-0046** (new, task T0).
- **Status:** Approved by the owner, 2026-12-25 (Q1–Q3 at their defaults)
- **Date:** 2026-12-25

> **What this teaches.** (1) ADR-0009's ordering rule across two *stores*: a file and a row cannot commit
> together, so choose the order whose leftover is harmless. (2) A shared mechanism is not a shared domain:
> each context keeps its own port and words, and the GD and file code knows no context. (3) A clean-up job
> is a way to lose data; every doubt must end in "delete nothing".

## Ubiquitous language

| Term | Means | Not to be confused with |
|---|---|---|
| **Header image** (`HeaderImage`) | The one optional picture of an article: key, width, height, alt text. A part of `Article`. | an image in the text (5i; still rendered as its alt text) |
| **Alt text** (`AltText`) | What the picture shows, for someone who cannot see it. Required whenever there is an image. | a caption (does not exist) |
| **Key** | 32 random hex characters naming the picture's files. New for every upload, never reused. | the article's id |
| **Large / thumbnail** | The two stored WebP files: longest side at most 1600 px and 400 px. Never enlarged. | the **original**, which is not kept |
| **Orphan** | A stored file no row refers to. | a **missing** file: a row refers to it and it is not there |
| **Sweep** | The daily job that deletes orphans older than 7 days. | discarding a replaced picture, which happens in the request |

## User story

As the **admin**, I want **to give an article a header picture with alt text, replace it and remove it**, so
that articles look finished in the lists, on their page and when shared. As the **operator**, I want
**uploads stored, served, cleaned up and backed up safely while only I can upload**, before members can.

## In scope

- On `/admin/articles/{id}/edit`: a picture section (file, alt text, current picture, Remove) with its own
  POST, separate from the article form.
- The picture in the four section lists (thumbnail), on the article page (large) and as `og:image`.
- The shared base: GD processing, the `media` volume, nginx `/media/`, the sweep, disk use in
  `/health/ready`, backup and restore steps, raised PHP limits, `gd` and `exif` in the image and CI.

## Non-goals (explicit, hold the line)

- **Nothing for 5d–5i:** no gallery, ordering, multi-file upload, upload limiter, admin moderation, body
  images. Plan D13 lists what they will need and why this base does not block it.
- **No picture on the "New article" page.** A new article is saved as a draft, then gets its picture (D3).
- No cropping, focal point, caption, credit, or third size; no `srcset`; no JPEG copy for `og:image`; no
  `twitter:*` tags. No picture in the "For sale now" or listing-page article links.
- **No original kept**, so no re-processing at better quality later.
- No colour management: GD drops the ICC profile, so a Display P3 photo looks slightly duller.
- No object storage, CDN, queue or virus scanner. No heartbeat for the sweep (D7).
- No PNG `eXIf` rotation (phones do not write it).

## Invariants

Editorial (series **E**, continuing):

| # | Rule | Kept by |
|---|---|---|
| **E-14** | An article has no header image or one **complete** one: key, width, height and alt text together | `HeaderImage`; one nullable column |
| **E-15** | The image may be set, replaced, re-described or removed in every status, and never changes status, slug or `publishedAt` | `Article` |
| **E-16** | Alt text is 1–200 characters after trimming spaces, one line, no control characters, valid UTF-8 | `AltText` |

Shared base (series **M**, Infrastructure rules, new):

| # | Rule | Kept by |
|---|---|---|
| **M-1** | A file is accepted by its **content**: JPEG, PNG or WebP, ≤ 10 MiB, ≤ 25,000,000 pixels, all checked **before** decoding | `MediaStore` |
| **M-2** | Only bytes produced by our own encoder are stored; no uploaded byte, name or metadata reaches the disk | `MediaStore` |
| **M-3** | Every upload gets a new random key; a stored file never changes | `MediaStore` |
| **M-4** | Files are written **before** the row that names them and deleted **after** the row stops naming them | the handlers |
| **M-5** | The sweep deletes only files older than 7 days that nothing refers to, and deletes **nothing at all** if any owner's list cannot be read or comes back empty while it has files to delete | `SweepMediaCommand` |
| **M-6** | Nothing under `/media/` is ever executed | nginx |

## Acceptance criteria

Fixture: **Ada**, `ROLE_ADMIN`; **Bob**, a member without it; draft article **A**, published article **P**.

### Domain (unit)

- [ ] **AC-1 (`AltText`, E-16)** — accepts 1 and 200 characters (Cyrillic counted by `mb_strlen`), refuses
      201, `""`, `"   "`, `\n`, `\t`, `"x\0"` (refused, not trimmed), invalid UTF-8. `"  A red guitar "` is
      stored `A red guitar`.
- [ ] **AC-2 (`HeaderImage`, E-14)** — accepts a 32-character lower-case hex key with width and height ≥ 1;
      refuses 31 or 33 characters, upper case, `../x`, width 0. `describedAs()` changes only the alt text.
- [ ] **AC-3 (`Article`, E-15)** — in all three statuses `illustrate()` sets and replaces and
      `removeHeaderImage()` clears (a no-op without one); status, slug and `publishedAt` stay equal.
      `revise()` keeps the image.

### Processing (integration, real GD)

- [ ] **AC-4 (sizes)** — 3000×2000 → 1600×1067 and 400×267; 2000×3000 → 1067×1600 and 267×400; 300×200 →
      300×200 twice; 5000×1 → 1600×1 and 400×1. Both files are WebP by content; stored width and height are
      the large file's.
- [ ] **AC-5 (rotation)** — a JPEG **and** a WebP with EXIF orientation 6 come out upright, with width and
      height swapped, checked by the colour of a known corner. Orientations 2–8 are covered for JPEG by a
      data provider. Broken EXIF = no rotation, no error.
- [ ] **AC-6 (metadata, M-2)** — a JPEG with GPS EXIF gives files in which `EXIF`, `XMP ` and `ICCP` chunks
      are absent and the source's marker string is not found. A JPEG with `<?php` in a comment: not found.
- [ ] **AC-7 (refusals, M-1)** — refused with AC-10's message and no file written: a text file named
      `x.jpg`, an SVG, a GIF, an animated WebP, 10 MiB + 1 byte, and a PNG whose **header** claims
      5001×5000 pixels (refused without a decode). A PNG with transparency keeps it.
- [ ] **AC-8 (memory)** — a 25-megapixel JPEG, progressive JPEG, PNG and WebP each upload successfully
      **through PHP-FPM** at `memory_limit = 256M`, EXIF-rotated ones included. Hand check on the production
      image; PNG is the tight one (plan D5).

### The admin's page

- [ ] **AC-9 (set, replace, re-describe, remove)** — Ada uploads to A: 303 to the edit page, two files under
      `articles/`, the picture in the preview. Uploading again: a new key, and the first two files gone.
      Changing only the alt text without choosing a file: the same key, no file touched. Remove: column
      `NULL`, files gone. All four work on P and show publicly at once.
- [ ] **AC-10 (refusals are readable)** — each re-renders the edit page with **422**, the error on its field,
      the typed alt text kept, the article unchanged and no new file: no file and no current picture →
      *Choose a picture.*; blank alt → *Describe the picture.*; wrong type, animated or unreadable → *Use a
      JPEG, PNG or WebP picture. Animated pictures are not supported.*; too large → names 10 MB; too many
      pixels → names 25 megapixels.
- [ ] **AC-11 (`post_max_size`)** — a POST over 12 MB, which PHP delivers empty, gives 422 with "too large",
      **not** an invalid-CSRF error.
- [ ] **AC-12 (the article form is untouched)** — saving the article form keeps the picture; a slug-taken 422
      (closed EntityManager) still shows the current picture; the article form has no file input.
- [ ] **AC-13 (wall)** — on both new routes: anonymous → `/login`; Bob → 403; bad CSRF → no change (422 on
      upload, 403 on Remove); unknown id → 404; GET → 405. No GET writes a row or a file.
- [ ] **AC-14 (delete)** — deleting draft A deletes its two files. A refused delete (P) deletes nothing.

### Public pages

- [ ] **AC-15 (lists)** — a card with a picture has one `<img>` with the thumbnail URL, alt text, `width`,
      `height` and `loading="lazy"`; a card without has no `<img>` and no placeholder. Still **1** statement.
- [ ] **AC-16 (article page)** — the large image with alt, `width` and `height`, not lazy; no layout shift in
      Chromium (hand check). `og:image` is **absolute** on the request's scheme and host, with
      `og:image:width`, `:height` and `:alt`. Without a picture none of the four tags exist. The statement
      budgets (1, or ≤ 4 with subjects) are unchanged.
- [ ] **AC-17 (not public)** — A and an unpublished article stay the same 404, and no public page contains
      their picture's URL. The file itself is reachable by whoever knows the URL (owner decision).

### Files, sweep, operations

- [ ] **AC-18 (failure order, M-4)** — with a repository that throws on save, an upload leaves the article
      unchanged, its **old** files present and at most two orphans. With an undeletable old file, a replace
      still succeeds and logs one warning.
- [ ] **AC-19 (sweep, M-5)** — `muzbar:media:sweep` deletes an unreferenced file 7 days + 1 s old; keeps one
      exactly 7 days old, a referenced file of any age (draft, published and unpublished), a file with a
      foreign name, and everything in a directory no owner claims. `--dry-run` deletes nothing and reports
      the same numbers. One line per run: kept, deleted, missing.
- [ ] **AC-20 (sweep fails safe, M-5)** — with two owners, one of which throws, **nothing** is deleted, in the
      other's directory either, and the exit code is not 0. The same when an owner returns an empty list
      while its directory has files due for deletion.
- [ ] **AC-21 (schedule)** — `debug:scheduler` lists the sweep daily at 03:41 UTC and the reminder unchanged.
- [ ] **AC-22 (nginx, M-6)** — on dev and prod: a stored file is 200, `image/webp`,
      `X-Content-Type-Options: nosniff`, `Cache-Control: public, max-age=31536000, immutable`; a missing
      file is nginx's 404 without that `Cache-Control`; a `.php` file placed in the volume is not executed;
      a directory is not listed; POST is 403.
- [ ] **AC-23 (health)** — `/health/ready` has `"disk":{"low":…,"used_percent":…}`; `low` is true from 90 %
      and when it cannot be read; the status code never depends on it.
- [ ] **AC-24 (image and deploy)** — the Docker build fails without JPEG, PNG or WebP support, `exif` or the
      10M limit. A deploy fails unless a file written by `app` is seen by a `messenger-worker` that can write
      there, and served by `https://muzbar.com/media/` with `nosniff`.
- [ ] **AC-25 (backup)** — the runbook's rehearsal has been run once: every key in the restored database has
      both files in the archive.
- [ ] **AC-26 (isolation)** — `EditorialIsolationTest` is green unchanged; a new scan proves
      `Infrastructure/Media` names no context and no context's table; Deptrac clean.
- [ ] **AC-27** — `make check` green twice in a row and in CI; tests write only under `var/media-test/`.

## Failure contract

| Condition | Expected behaviour |
|---|---|
| Wrong type, animated WebP, unreadable, > 10 MiB, > 25 MP, no file, blank alt | 422, message on the field, nothing stored, not logged |
| Animated PNG | Accepted; its still image is used |
| A cut-off JPEG that GD can still open | Accepted, with a grey area the admin sees in the preview |
| File over PHP's 10M but POST under 12M | PHP's upload error on the file field, 422 |
| POST 12–16 MB | 422 "too large" (AC-11) |
| POST over nginx's 16 MB (dev: 32) | nginx's own 413 page; nothing reaches PHP |
| Volume missing, read-only or **full** while writing | 500, `error` to Sentry, article unchanged, partial files removed. A short write counts as a failure |
| Crash or lost race after the files, before the row | Article unchanged; two orphans, swept after 7 days |
| Crash after the row, before discarding old files | New picture live; old files swept |
| Old file cannot be deleted | Request succeeds, one `warning`; swept later |
| Two tabs upload at once | Last write wins; the loser's files are orphans |
| Alt text saved while another tab replaces or removes the picture | 422 on the picture field, nothing written; the page shows the stored picture |
| Article deleted in another tab during an upload | No row changes; the files are orphans; next page 404 |
| Sweep cannot read an owner's list, or it is empty while its files are due for deletion | Nothing deleted anywhere, exit ≠ 0, `critical` → Sentry, next run tomorrow |
| Worker down at 03:41 | That day is skipped; harmless |
| A row's file is missing (bad restore) | Broken picture with its alt text; the sweep reports `missing` |

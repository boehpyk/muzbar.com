---
paths:
  - "src/src/Infrastructure/Media/**"
  - "src/src/**/*Image*"
  - "src/src/**/Media/**"
  - "src/tests/**/*Image*"
  - "src/tests/**/Media/**"
  - "docker/nginx/**"
  - "docker/php/**"
---

# Media: uploaded pictures

**Files behind a port per context** ([ADR-0046](../../docs/adr/0046-images-files-in-a-volume-behind-a-port-per-context-processed-by-gd-in-the-request.md);
runbook docs/infrastructure.md §*Media (runbook)*):

- **`Infrastructure/Media` knows no context** (`MediaIsolationTest`). A context states its own port, and its adapter
  translates to `MediaStore`, owns one directory name and implements `MediaReferences` (tagged by `_instanceof`).
- **Files before the row, old files after it (M-4).** The reverse leaves a public page with a broken picture and no
  original to repair it from. A failed save cleans up nothing: the sweep does.
- **Rewriting a row without new files is a compare-and-set on its key** (`redescribeHeaderImage()`), never `save()`: a
  request that lost a race would name files the winner has already discarded. A listing's photos get the same from a row lock (`listing`), a place's from its `version` (`directory`).
- **The sweep deletes nothing on any doubt (M-5)**: an owner's list that throws, or that is empty while its directory has
  files due, or two owners on one directory. Never add a catch there. Originals are not kept, so a wrong delete is final.
- **A context that forgets to register leaks files instead of losing them**: unclaimed directories are never swept.
- **`article-body` is unclaimed on purpose (M-6)**: only an article's Markdown names a body picture, and its key may wait in an unsaved text or come
  back later, so the application never deletes one. **Never claim it with a search of the raw text**: that misses what the renderer accepts
  (`&#97;` is an `a`) and loses late-saved pictures. `ArticleImages` answers for `articles` only.
- **Judge the bytes, before decoding**: size, sniffed type, pixels from the header. Never the client's name or MIME type.
- **Free the original before rotating, and rotate the large copy.** Rotating 25 MP needs a second 95 MiB bitmap. Through
  FPM on the production image all formats pass at 256M and still at 200M; PNG fails at 120M (measured 2026-12-25).
- **`imagewebp($img, $path)` returns `true` on a full disk** and leaves a cut-off file: encode into memory, then compare
  the written length.
- **`exif_read_data()` reads a WebP's `EXIF` chunk from a stream, but refuses one that starts with `Exif\0\0`** — strip it.
- **GD calls that read an upload are silenced with `@` and checked for `false`**: with debug on, the warning would be an
  exception where prod returns `false`.
- **Never `tempnam()` for a stored file** (0600: nginx is another user). Modes are set explicitly, whatever the umask.
- **A stored file never changes** (new key per upload); nginx sends `immutable`. Never overwrite one.
- **An upload form has its own route.** Over `post_max_size` Symfony marks *every* form the page handles as submitted;
  and a 422 of a shared form would drop the chosen file. A form re-rendered under another URL needs an explicit `action`.
- **If the `media` mount is missing, uploads succeed into the container's own layer** and vanish when it is recreated:
  the image has a writable `/srv/media` too. Only `deploy.yml`'s probe catches it.
- **`docker compose down -v` deletes the pictures.** A database dump without its media archive is not a backup; dump the
  database first.
- **Members' uploads need a per-user limit** (`photo_upload`, 100 per 24 h, **one bucket for listings and places**: it protects the box, not a context), consumed last, just before decoding:
  what is refused for nothing costs no token.
- **Several files are several requests** (`photo_upload_controller.js`), one after the other: the 10 MB / 12 MB limits stay as they
  are. **The script never retries**, because an upload is not idempotent: no usable answer means "not confirmed" and the batch
  stops. The browser itself may resend a POST whose connection died, so a duplicate photo is rare but possible.
- **A refusal after `keep()` discards its own files; any other failure does not** (the commit may have succeeded).
- **Erasure is the one place where files go before the row** (ADR-0047): see `erasure`. Everywhere else M-4 holds.
- **While no listing has a photo, one old orphan in `listings/` stops the whole sweep** (`critical` daily). One photo ends it.
  The same for `places/`, where it is likelier: there are fewer places.
- **A POST over 12 MB shows PHP's warning page in dev only** (`display_errors = On`); production answers 303 "too large".

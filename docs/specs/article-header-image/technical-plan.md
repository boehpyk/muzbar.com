# Technical Plan: article-header-image

> The *how*. Figures marked **measured** come from a throwaway container on the dev machine on 2026-12-25
> (`php:8.4.28-fpm` + `install-php-extensions gd exif`, and `nginx:1.27-alpine`), not from the box.

## Decisions

**D1. `HeaderImage` is a value of `Article`, in one nullable `jsonb` column.** Nothing points at it and there
is at most one: ADR-0017's test says part, not aggregate (`Subjects` got the same answer). One column makes
E-14 ("complete or absent") true by construction; four nullable columns would need a rule.
`header_image jsonb NULL` = `{"key","width","height","alt"}` through `HeaderImageType`, in `SubjectsType`'s
shape. The keys are frozen: the sweep's query names `key`.

Doctrine writes only changed columns, so an article save racing an upload cannot revert the picture, and the
reverse. No `version` is needed (ADR-0041 d.8 stands).

**D2. Alt text is required.** It is also `og:image:alt`, an article picture is content rather than decoration,
and the admin has the picture in front of them. 200 characters, one line.

**D3. The upload is its own POST, on the edit page only.** Reasons:

- A browser never refills a file input. In the article form, every 422 (a blank lede, a taken slug) would
  silently drop the chosen file. Apart, there is nothing to lose, and a closed EntityManager stays the
  article form's problem.
- `ReviseArticle` replaces everything it carries; a missing file would be ambiguous between keep and remove.
- 5d uses the same shape, and a new article has no id to attach to.

Cost: two steps for a new article; saving the draft already lands on the edit page. Unsaved text in the other
form is lost when the picture is sent, so the section says "Save your changes to the text first."

It has its **own route**, `POST /admin/articles/{id}/image`, not a second form on the edit route: when
`post_max_size` is exceeded Symfony marks *every* form handled in that request as submitted.

It is a **Symfony form**, not a hand-written token check, and that solves `post_max_size`: the form's request
handler and its CSRF listener both ask `hasPostMaxSizeBeenExceeded()`, skip the token and add "too large"
(`vendor/symfony/form/…/HttpFoundationRequestHandler.php`, `…/CsrfValidationListener.php`, 7.4.23). Remove is a
plain CSRF POST like Unpublish (`ArticleAdminController.php:158-177`).

The file field is optional when a picture exists: alt text alone is then changed. The original is not kept,
so asking for a re-upload to fix a typo would be asking for a file the admin may not have.

**D4. Editorial's port, and bytes across Application.** In `Domain/Editorial/Port/`:

```php
interface HeaderImages
{
    /** @param string $uploadedFile path of a local temporary file  @throws InvalidHeaderImage */
    public function keep(string $uploadedFile, AltText $alt): HeaderImage;

    /** Best effort and never throws: what is left behind is swept. */
    public function discard(HeaderImage $image): void;
}
```

A **path**, not the bytes and not `UploadedFile`: a string crosses every layer, no 10 MB string is copied, and
`getimagesize()`, GD and `exif` read files directly. The controller passes `$file->getPathname()`; the client's
name and MIME type are never read.

*Where the adapter sits.* One class cannot implement every context's port: `keep()` must return Editorial's
`HeaderImage` here and Listing's own type in 5d. So "one adapter in `Infrastructure/Media`" becomes **one
engine there plus a thin translation per context**:

| Class | Knows |
|---|---|
| `Infrastructure/Media/MediaStore` | GD, files, URLs, a directory name it is given. No context |
| `Infrastructure/Media/MediaReferences` (interface) | "which keys are in use in your directory" |
| `Infrastructure/Media/SweepMediaCommand` | the store and every `MediaReferences` |
| `Infrastructure/Editorial/Media/ArticleImages` | implements **`HeaderImages`** and **`MediaReferences`**; owns the directory `articles`; the only one to query `editorial_article` |

This keeps `EditorialIsolationTest` green unchanged: Domain and Application import nothing foreign, and
the table is named only under `Infrastructure/Editorial/` (`EditorialIsolationTest::testEditorialsTablesAreNamedOnlyUnder…`). Deptrac
allows Infrastructure → Infrastructure. The table's owner answers for its table (ADR-0019).

**D5. Processing, in this order** (`MediaStore::keep(string $directory, string $file): StoredImage`, a small
readonly `key, width, height`; refusals are `UnusableUpload`, which `ArticleImages` turns into
`InvalidHeaderImage`):

1. `filesize() ≤ 10 MiB`. PHP's limit normally answers first; this one also holds in tests and CI.
2. `getimagesize()` reads the header only: type must be JPEG, PNG or WebP; `width × height ≤ 25,000,000`.
3. Decode with the function for the **sniffed** type, silenced with `@` and checked for `false`. Without `@`,
   dev and test (debug on) would throw where prod returns `false`.
4. `imagecopyresampled()` to the large size, alpha preserved; **free the original**. Not `imagescale()`,
   which aliases at large reductions.
5. **Rotate the large copy**, then make the thumbnail from it.
6. Encode WebP, quality 80 **into memory**, then `file_put_contents()` and compare the length. **Measured:
   `imagewebp($img, $path)` returns `true` on a full disk and leaves a cut-off file.** On any failure,
   remove what was written and throw.

*Memory.* 25 MP × 4 bytes = 95 MiB per decoded bitmap. Rotating the full bitmap needs a second one. Measured
at 25.0 MP, without the framework:

| | PHP peak, rotate last (chosen) | PHP peak, rotate first | Process RSS (chosen) |
|---|---|---|---|
| JPEG | 111 MiB | 215 | 140 (progressive: 202) |
| PNG | **197 MiB** (GD holds rows and bitmap) | 215 | 226 |
| WebP | 111 MiB | 215 | 227 (libwebp's buffer is outside `memory_limit`) |

So `memory_limit = 256M` (`docker/php/php.ini:2`) stays: about 59 MiB is left for Symfony on the worst PNG.
That is thin and **not verified in the real app**, hence AC-8. If it fails: one
`ini_set('memory_limit', '384M')` in `MediaStore`, not a global raise. The pool is the stock
`pm.max_children = 5` (docs/infrastructure.md:860), so the worst case is 5 × ~250 MiB ≈ 1.2 GiB of the
shared 8 GB. Time: 0.8–1.0 s of one core.

*Orientation.* JPEG: `@exif_read_data()`. PHP does not read EXIF from WebP, but a WebP's `EXIF` chunk is a TIFF
block and `exif_read_data()` accepts it from a `php://memory` stream (**measured**, with and without the
`Exif\0\0` prefix). So: about ten lines walking the RIFF chunks with bounds checks. Anything unexpected =
orientation 1.

*Animation.* No detection code: GD cannot open an animated WebP (measured: `false`) and reads an APNG's still
image.

*Names.* `bin2hex(random_bytes(16))`: 128 bits. Files are `articles/{key}-large.webp` and `-thumb.webp`,
created 0644 under umask 022, so nginx (uid 101) can read what www-data (uid 33) wrote. Never `tempnam()`:
it creates 0600.

**D6. Order of writes: a leftover file is harmless, a dangling reference is not.** One rule (M-4), said at each
call site beside ADR-0009's other answers:

| Act | Order | Left by a crash |
|---|---|---|
| Set | files → row | two orphans |
| Replace | new files → row → discard old | new or old orphans |
| Remove | row → discard | orphans |
| Delete article | row → discard | orphans |

The reverse would leave a public page with a broken picture and nothing to repair it from. A failed save does
not clean up after itself: the sweep does.

**D7. The sweep: every doubt ends in "delete nothing".** `muzbar:media:sweep [--dry-run]`:

1. Collect every `MediaReferences` (tagged `app.media_references` by `_instanceof`, like `PersonalDataHolder`,
   `services.yaml`). **All lists are read before the first delete**; an exception propagates, so nothing has
   been deleted yet.
2. Work out every deletion before making one. An owner whose list is **empty while its directory has files to
   delete** throws too. It costs one `if`, and without it an empty or wrong database would lose every picture,
   whose originals we do not have. Accepted: orphans left when no article has a picture make the job report an
   error from day 7 until one does.
3. In each claimed directory: files named `^[0-9a-f]{32}-(large|thumb)\.webp$`, `mtime` more than 7 days before
   the `Clock`'s now, key not listed → `unlink`. Unknown names and unclaimed directories are never touched,
   so a context that forgets to register **leaks files instead of losing them**.
4. Report kept, deleted and **missing** (referenced, not on disk) per directory.

*Why it cannot delete a file in use or in upload:* a key is written to a row within its own request, seconds
after the file, and is never used again once dropped. A file unreferenced at 7 days can no longer become
referenced. `mtime` survives a `tar` restore.

It runs from `DefaultSchedule` as `RecurringMessage::every('1 day', …, from: '2026-01-01T03:41:00+00:00')`.
The anchor is load-bearing (ADR-0032 d.1). A missed day needs no replay. One INFO line on a new `media`
channel, routed to the `pruning` handler and excluded from `main` in prod and test, or `fingers_crossed`
drops it (`monolog.yaml:82-97,114-149`). **No heartbeat or health entry:** a failing run reaches Sentry as
`critical`, a silent one costs only disk, and disk is now reported. 7 days is a constant.

**D8. The volume.** Named volume `media`, mounted at **`/srv/media`** in `app` and `messenger-worker` (rw; the
sweep runs in the worker) and in `nginx` (`:ro`). Not under `public/`: nginx mounts that read-only, so a
mount point could not be created in it, and `public_assets` is refilled by the image on every start.

- *Ownership:* the Dockerfile's `base` stage creates `/srv/media` owned by www-data, so dev and prod both
  seed an empty volume. **Measured: even if nginx mounts the empty volume first (root:root), mounting it
  in the app image next makes it 33:33.** Prod runs `app` and the worker as www-data (`Dockerfile`, `USER`).
- In dev, FPM writes as www-data and console commands run as root. The sweep never creates a directory, so it
  cannot leave a root-owned one behind.
- *Path:* a container parameter `app.media_dir: /srv/media`, overridden under `when@test` to
  `%kernel.project_dir%/var/media-test`. **No env var:** the value never differs between boxes.
- The dev override needs no change (Compose merges volumes by target), but dev must be rebuilt for `gd`.
- `docker compose down -v` deletes the pictures along with the database.

**D9. nginx**, in `default.conf` **and** `dev.conf` (measured as written):

```nginx
location ^~ /media/ {          # ^~: the \.php$ regex below is never consulted
    root /srv;                 # /media/articles/x -> /srv/media/articles/x; no alias traversal
    limit_except GET { deny all; }
    types { image/webp webp; }
    default_type application/octet-stream;
    add_header X-Content-Type-Options nosniff;
    add_header Cache-Control "public, max-age=31536000, immutable";   # not sent on a 404
    try_files $uri =404;
}
```

`immutable` is safe because of M-3. No PHP location is reachable, so a `.php` file would be sent as bytes.

**D10. Limits.** `upload_max_filesize = 10M`, `post_max_size = 12M` in `php.ini` (today the defaults, 2M and
8M, **measured** in the container). nginx already allows 16m (dev 32m): unchanged. The compose labels
add no Traefik body limit. Traefik's configuration is not in this repository: recent versions stop reading
a request after 60 s by default, which 10 MB over ~1.4 Mbit/s would hit (check on the box; it matters for 5d).

**D11. Pages.**

- Three of `DbalArticles`' reads gain `image: ?HeaderImage` (`published`, `findPublished`,
  `findForAdmin`; not the admin table), decoded by `HeaderImageType`. No new statement.
- A Twig function `article_image(image, 'large'|'thumb')` returns the path from `MediaStore`'s one URL rule.
  Its output is autoescaped.
- Large image in `_article.html.twig` between lede and body, so the admin preview has it. Thumbnail in
  `index.html.twig`. `width` and `height` are the large file's in both (same ratio); SCSS sets
  `height: auto`. The admin preview relies on Tailwind's image reset.
- `og:image` = `absolute_url(article_image(…))` in `show.html.twig`, the same request-based host as the
  canonical link (line 11). Drafts have no public page, so no tag.

**WebP in `og:image`** is acceptable given the two-file decision, with a known gap: secondary sources agree on X,
mostly on Facebook, disagree on LinkedIn and call WhatsApp unreliable. The failure is a link card without a
picture. Not a one-way door: a JPEG can be made from the large WebP later.

**D12. Disk use in `/health/ready`: reported, never gated**, like every job there
(`HealthController.php:100-111`): a 503 takes a working container out of service and frees no space. A sibling
of `jobs`: `"disk":{"low":bool,"used_percent":int|null}`, from `disk_total_space()`/`disk_free_space()` on the
media directory, i.e. the Docker disk that also holds PostgreSQL. `low` starts `true` and is argued down
(`< 90`). Percent only, because the endpoint is public. Key order is contract for the monitor.

**D13. What 5d–5i will need (not built).** `MediaStore` takes a directory and returns key, width and height: 5d
adds a directory, a port and a `MediaReferences`. Written down for them: 5d must delete files in its
`PersonalDataHolder` (**`ErasureCompletenessTest` sees tables, not files**); needs an upload limiter, since each
upload costs ~1 s of the CPU `/browse` is bound by and up to ~250 MiB; and should check Traefik's timeout.

**D14. Erasure is unaffected.** `editorial_article` names no person and stays in `HOLDS_NO_PERSON`; EXIF and GPS
are dropped. A picture *of* a person is removed by the admin on request. Backups keep it until rotated
(ADR-0044's existing residual).

## Domain layer

- `ValueObject/AltText` (`MAX_LENGTH = 200`, `ArticleLede`'s rules) and `ValueObject/HeaderImage` (`of(key,
  width, height, alt)`, `describedAs(AltText)`, accessors). Exceptions `InvalidAltText`, `InvalidHeaderImage`.
- `Article`: `private ?HeaderImage $headerImage = null`; `illustrate(HeaderImage)`, `removeHeaderImage()`,
  `headerImage()`. `draft()` and `revise()` keep their signatures.
- Port `HeaderImages`. **No event**: nothing listens (ADR-0008, ADR-0041 d.8).

## Application layer

- `SetHeaderImage(articleId, ?uploadedFile, altText)`: find → `AltText` → `keep()`, or `describedAs()` when no
  file and an image exists, or `InvalidHeaderImage::missing()` → `illustrate()` → `save()` → discard the
  previous one **only if its key changed**. Alt text is judged before the slow work.
- `RemoveHeaderImage(articleId)`: find → remember → remove → `save()` → discard.
- `DeleteArticleHandler`: after `remove()`, discard. The refusal (E-11) still comes first.
- Idempotency: a double-submitted upload replaces itself; a repeated Remove is a no-op.

## Infrastructure layer

- **Persistence:** `HeaderImageType` (`editorial_header_image`), mapping, `DbalArticles`.
- **Media:** `MediaStore`, `StoredImage`, `UnusableUpload`, `MediaReferences`, `SweepMediaCommand`; `ArticleImages`.
- **HTTP:** `ArticleImageFormType`; two actions on `ArticleAdminController`; the edit page's rendering moves to a
  private method shared by `edit()` and the upload's 422.
- **DI:** the alias, the tag, `app.media_dir`.
- **Image and CI:** `gd exif` in `install-php-extensions` (`Dockerfile:8`) and in `ci.yml`'s `extensions`;
  `ext-gd` and `ext-exif` in `composer.json`; a build assertion in `base`, after `php.ini` is copied, so it
  covers dev and prod: `gd_info()` has JPEG, PNG and WebP, `exif_read_data` exists, `upload_max_filesize` is `10M`.

## Interface boundary & input contract

| Route | Accepts | Answers |
|---|---|---|
| `POST /admin/articles/{id}/image` (`admin_article_image`) | `article_image_form[file, alt, _token]`; file input has `accept="image/jpeg,image/png,image/webp"` (a hint only) | 303 · 404 · 422 |
| `POST /admin/articles/{id}/image/remove` (`admin_article_image_remove`) | `_token` | 303 · 403 · 404 |
| `GET /media/articles/{key}-{large\|thumb}.webp` | nginx only | 200 · 404 |

`alt` has `trim: false` and no constraints, like the other article fields: the VO is the only bound.

## Data & migrations

`ALTER TABLE editorial_article ADD header_image JSONB DEFAULT NULL`. No index: the sweep reads all rows, a few
hundred. Backward compatible, so the previous image still runs after it. **Migrate before or with the code**: the
new code selects the column, so the sections and `/admin/articles` are 500s until then (the usual window).

## Operations (what the runbook must say)

**Deploy.** `docker-compose.yml` and `default.conf` are already copied by `deploy.yml`; `up -d app nginx` creates
the volume. Add, after the worker is up: `app` writes `/srv/media/deploy-probe.webp` containing the SHA; the
worker reads the same SHA and passes `test -w /srv/media`. Add to the smoke check:
`https://muzbar.com/media/deploy-probe.webp` returns that SHA with `nosniff`. The probe stays: it sits outside
every claimed directory and the next deploy overwrites it.

**Backup.** `make media.dump` → `backups/media_<timestamp>.tar`, in `db.dump`'s `.part` shape:
`docker compose exec -T app tar -C /srv/media -cf - .` (no gzip: WebP does not compress).
**Database first, then media, straight after.** Then a picture added in between is only an orphan; the other
order would give a row without its file. What remains is a picture *removed* in between, which is rare. A
database dump without its media archive is not a backup.

**Restore.** Stop `messenger-worker` (the sweep must not meet a half-restored database) → restore the database →
`docker compose exec -T app tar -C /srv/media -xpf - < <archive>` → `muzbar:media:sweep --dry-run`, expect
`missing 0` → start the worker. **Rehearsal** adds a step before the scratch database is dropped: every
`header_image->>'key'` in it has both names in `tar -tf`. Nothing is unpacked over production.

**Owner:** a keyword monitor on `"disk":{"low":true`; an off-box copy is still the open item in *Backups*.

## Test plan

- **Domain unit:** AC-1–AC-3.
- **Application:** the handlers with a recording `HeaderImages` and repository: order of calls (M-4), no discard on
  an alt-only change or a refused delete.
- **Integration:** `MediaStore` against real GD (AC-4–AC-7), the sweep with two fake owners (AC-19, AC-20), persistence,
  the disk section. Small committed fixtures under `tests/Fixture/images/`: oriented JPEG and WebP, GPS JPEG,
  animated WebP; the rest are generated.
- **Functional:** AC-9–AC-18. AC-11 by a `CONTENT_LENGTH` over the limit with an empty body.
- A trait `ClearsMediaDir` empties `var/media-test/` in `setUp()` and `tearDown()`: **DAMA does not roll back files.**
- The 25 MP cases stay out of the suite: PHPUnit's process already holds memory, so it would prove nothing about FPM.
- **Mutations:** (a) row before files; (b) discard before save; (c) discard on alt-only change; (d) drop the pixel check;
  (e) trust the client's MIME; (f) rotate dropped for WebP; (g) write length unchecked; (h) sweep catches an owner's
  exception; (i) empty-list guard removed; (j) `>` → `>=` at 7 days; (k) sweep unclaimed directories; (l) relative
  `og:image`; (m) disk changes the status code.

## Risks / open questions

1. **PNG at 25 MP is close to `memory_limit`** and unproven in the app (AC-8; fallback in D5).
2. **The originals are gone**, so a sweep or restore mistake is final until backups run: hence D7's guards. No
   scheduled backup exists today.
3. **WebP link cards** may lack a picture on WhatsApp or LinkedIn (D11).
4. **Media shares the disk with PostgreSQL**; a full disk stops both. `low` at 90 % helps only if monitored.

Owner questions. The plan was approved on 2026-12-25 without changes, so the defaults stand:

- **Q1.** "1600 px" and "400 px": the **longest side**, so a tall picture stays within it too, instead of the width. Default: longest side.
- **Q2.** Is a picture-less WhatsApp or LinkedIn card acceptable? Default: yes; check with a real link after deploy.
- **Q3.** Where on the article page? Default: between the lede and the text.

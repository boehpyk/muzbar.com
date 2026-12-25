# Task List: article-header-image

> One commit each on `feature/article-header-image`, reviewable in under five minutes, `make check` before each.
> The agent is in brackets. Hold the deploy until T27.

- [x] T0 [devops, owner reviews]: **ADR-0046** (`/adr`): files in a volume behind a port per context, GD in the
      request, WebP only, file before row, fail-safe sweep, `/media/` by nginx. Dated amendments: 0032 (second
      scheduled job), 0041 (header image; image rules), 0044 (files are not seen by the completeness test).
      **Constitution §3**: a "File storage" row. Commit with the owner's pending roadmap edit, if they agree.

## Domain [domain-modeler]
- [x] T1: `AltText`, `InvalidAltText` (E-16).
- [x] T2: `HeaderImage`, `InvalidHeaderImage` (E-14).
- [x] T3: `Article::illustrate()`, `removeHeaderImage()`, `headerImage()`; class docblock E-14…E-16.
- [x] T4: port `HeaderImages` (plan D4).

## Application [domain-modeler]
- [x] T5: `SetHeaderImage` and handler; the write order explained at the call site (D6).
- [ ] T6: `RemoveHeaderImage` and handler; `DeleteArticleHandler` discards after `remove()`. **Lands together with T12**:
      a port without an adapter breaks the existing delete route.

## Platform [devops]
- [ ] T7: Dockerfile: `gd exif`, `/srv/media` owned by www-data, the build assertion; `php.ini` limits; `ci.yml`
      extensions; `ext-gd`, `ext-exif` in `composer.json` and the lock.
- [ ] T8: the `media` volume in `app`, `messenger-worker` (rw) and `nginx` (ro).
- [ ] T9: nginx `/media/` in `default.conf` and `dev.conf`; hand-check AC-22 on dev.

## Infrastructure [symfony-dev]
- [ ] T10: `HeaderImageType`, mapping, migration; `make migration.make` empty afterwards.
- [ ] T11: `MediaStore`, `StoredImage`, `UnusableUpload`, `app.media_dir` with its test override. Checks, resize,
      write, URL, discard; **no rotation yet**.
- [ ] T12: rotation: JPEG, and the WebP `EXIF` chunk. Then `ArticleImages` as `HeaderImages` with its alias.
- [ ] T13: `DbalArticles` returns the image; the `article_image()` Twig function.
- [ ] T14: `ArticleImageFormType`, the upload and Remove actions, the edit page's section and shared rendering.
- [ ] T15: `_article.html.twig`, `index.html.twig`, `og:image` tags, SCSS.
- [ ] T16: `MediaReferences`, its tag, `ArticleImages::keysInUse()`, `SweepMediaCommand`, the `media` log channel.
- [ ] T17: the daily entry in `DefaultSchedule`.
- [ ] T18: `disk` in `/health/ready`.

## Tests [qa]
- [ ] T19: Domain unit tests (AC-1–AC-3); handler order tests (AC-18).
- [ ] T20: `ClearsMediaDir`, image fixtures, `MediaStore` tests (AC-4–AC-7).
- [ ] T21: admin functional tests (AC-9–AC-14).
- [ ] T22: public page tests (AC-15–AC-17) and statement budgets.
- [ ] T23: sweep, schedule and health tests (AC-19–AC-21, AC-23); `MediaIsolationTest` (AC-26).
- [ ] T24: mutations (a)–(m); suite twice; CI-mode run (AC-27).

## Operations [devops]
- [ ] T25: `deploy.yml`: the volume probe and the `/media/` smoke check (AC-24).
- [ ] T26: `make media.dump`; docs/infrastructure.md: backup order, restore, rehearsal step, disk monitor, the sweep.

## Close
- [ ] T27 [owner + devops]: hand checks: the four 25 MP files through FPM on the production image (AC-8), a phone
      photo, layout shift, JS off.
- [ ] T28: docs: new `.claude/rules/media.md` (with `paths:`) and its row in CLAUDE.md, plus the sweep command there;
      `editorial.md`, `infrastructure.md`, `erasure.md` (files) and `testing.md` (files survive DAMA);
      `docs/history.md`; the roadmap tick; `FORboehpyk.md`.
- [ ] T29: `/verify` → reviewer PASS, every AC checked.
- [ ] T30 [owner]: deploy; then AC-22 and a shared link on production, the disk monitor, the backup rehearsal (AC-25).

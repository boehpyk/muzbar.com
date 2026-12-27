# Task List: article-body-images

> One commit each on `feature/article-body-images`, reviewable in under five minutes, `make check` before each. The agent is in brackets.
> `docs/specs/listing-photos/task-list.md` has an unrelated edit of the owner: do not commit it with this.

- [x] T0 [owner]: answer Q1 and Q2 (plan). **Both at their default (owner, 2026-12-26).** **Then** [devops, owner reviews]: the dated amendments of ADR-0046 and ADR-0041 (plan D9).

## Domain [domain-modeler]
- [x] T1: docblocks only: `ArticleText` (E-13 now allows our own body pictures) and `InvalidHeaderImage` (its sentences serve both kinds). No behaviour.

## Application
- [ ] None (plan D2).

## Infrastructure [symfony-dev]
- [x] T2: `MediaStore::sizeOf()`.
- [x] T3: `BodyPictures`: directory, URL pattern, `keep()`, `markdown()`, `find()`; the refusal `match` shared with `ArticleImages`. The docblock states M-6 and why it is **not** a `MediaReferences`.
- [x] T4: `ArticleImageRenderer` replaces `ImageAsAltTextRenderer`; `ArticleMarkdown` takes `BodyPictures`; its docblock follows. **With it**, `ArticleMarkdownTest::setUp()` gets the new argument [qa], or the build is red.
- [x] T5: `ArticleBodyPictureFormType`, the route, `admin/picture.html.twig` (snippet or refusal).
- [x] T6: `_picture_form.html.twig` on the new and edit pages, `target="_blank"`. Complete without JavaScript from here. **With it**, `ArticleImageAdminTest.php:328` counts two file inputs [qa].
- [x] T7: `article_picture_controller.js`, the wrapper, the target on the text field, the status line. The docblock says why `execCommand`, why trying again is safe, and why the answer is a page.
- [x] T8 [devops]: the Dockerfile `ls` line and the `deploy.yml` pattern (AC-23).

## Tests [qa]
- [x] T9: `ArticleMarkdownTest`: AC-1 to AC-5, the round trip AC-7. Expected outputs of the existing cases stay untouched.
- [x] T10: `MediaStoreTest` (`sizeOf()`: present, missing, not an image) and the sweep (AC-20).
- [x] T11: `ArticleBodyPictureTest`: AC-6, AC-8 to AC-11, AC-21, AC-22, and the markup the script reads.
- [x] T12: `ArticlePictureScanTest`: AC-19, AC-23.
- [x] T13: mutations (a) to (j), one at a time, each result written here; the suite twice, never two at once; once with `-d zend.assertions=-1` (AC-24).
  **Result (2026-12-27): all ten caught.** Each was applied alone, its test files run, the file restored and the non-test diff seen empty.

  | | Mutation | Caught by |
  |---|---|---|
  | a | pattern without `^` | `ArticleMarkdownTest`: another site, our own absolute URL, protocol-relative, `data:`/`javascript:` before the path (5) |
  | b | pattern without `$` | `ArticleMarkdownTest`: query, fragment, longer extension, trailing slash and space (7) |
  | c | `articles` accepted as directory | `ArticleMarkdownTest`: a header image (1) |
  | d | file check dropped | `ArticleMarkdownTest`: missing, empty, not an image; `ArticleBodyPictureTest`: the page with a missing file |
  | e | raw HTML in `alt` | `ArticleMarkdownTest`: raw HTML vanishes (1) |
  | f | tag built by hand, `alt` unescaped | `ArticleMarkdownTest`: escaping, and three round trips |
  | g | snippet without escaping | `ArticleMarkdownTest`: 14 round trips |
  | h | `AltText` after `keep()` | `ArticleBodyPictureTest`: the two AC-9 cases and six description refusals |
  | i | `BodyPictures` claims its directory, keys from the text | `SweepMediaCommandTest`: AC-20 (the sweep refuses: nothing refers to any file in `article-body`) |
  | j | refusal answered with 200 | `ArticleBodyPictureTest`: 18 refusal cases |

  Suite: 5303 tests, 14 skipped, green with `-d zend.assertions=-1` and again in this commit's hook. CI itself has not run (not pushed).

## Close
- [ ] T14 [owner + devops]: hand checks on dev, AC-12 to AC-18: Chrome and Firefox, a phone, a screen reader, JavaScript off. Write each result here.
      **2026-12-27, scripted in Chromium only (`/verify`):** AC-12, 14, 15, 17, 18 pass (AC-18 at 375 px wide with a delayed picture: no layout shift).
      AC-13: the first Ctrl+Z removes the snippet. The second does **not** reach the text if the description was typed after it: Chromium keeps one
      undo history per page, so that press goes to the emptied description field (and moves the focus there); the third undoes the text. Nothing is lost.
      AC-16: tab order, `role="status"`, one request for two presses, focus back in the text: pass.
      **Left for the owner:** Firefox (AC-13), a screen reader (AC-16), a real phone.
- [x] T15: docs (disk figures are recorded at the deploy, T17).
      `.claude/rules/editorial.md`: the "images as alt text" rule becomes E-13's new form; the server writes the snippet; the markup the script reads; changing the URL shape or directory turns every existing body picture into text.
      `.claude/rules/media.md`: M-6; `article-body` is unclaimed on purpose, **never claim it with a search of the raw text**; `ArticleImages` does not cover it.
      `.claude/rules/frontend.md`: the controller reads the answer page; `execCommand` is deliberate.
      `docs/infrastructure.md` §*Media (runbook)*: deleting one body picture by hand (text first, then its two files; browsers may keep a copy), no sweep, the count check in the rehearsal.
      `docs/roadmap.md`: tick 5i, and the exception in the shared decisions. `CLAUDE.md`: status "Images are in progress (5h left)", or "Images are complete" if 5h ships first; it is under 30k characters.
      `docs/history.md`: the slice's story, at the end. `FORboehpyk.md`: the clean-up that must not exist; a string that looks different and is the same (`&#97;`); asking the file for its size instead of remembering it.
      `docs/infrastructure.md`: record the disk figures at this deploy.
- [ ] T16: `/verify` → reviewer PASS, every AC checked.
- [ ] T17 [owner]: deploy (no migration, no order to keep); add a picture to a real draft, look at its preview, publish or delete the draft.

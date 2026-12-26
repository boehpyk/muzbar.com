# Technical Plan: article-body-images

> The *how*. **Read** = found in the code on 2026-12-26. **Measured** = a throwaway script in the dev `app` container the same day (league/commonmark 2.10.15); nothing was
> kept. Paths are relative to `src/` unless they start with `docs/`, `docker/` or `.github/`.

## Decisions

**D1. A body picture is recorded nowhere but in the text, and nothing deletes it (M-6).** Its files go to their own directory, `article-body`, which **no `MediaReferences` claims**.
"A directory nobody claims is never swept" is already the sweep's rule (`src/Infrastructure/Media/MediaReferences.php:11`, `SweepMediaCommand.php:64`), so this costs no code.

The sweep is safe today because "its key is written to a row seconds after the file, and is never used again once dropped" (`SweepMediaCommand.php:24-26`). **Neither half
holds for a body picture**: the key waits in an unsaved text, and can come back from another article, a note or an undo. The originals are not kept (ADR-0046 d.5).

| Case | Never delete (chosen) | Derive keys from the text | Store keys on `Article` |
|---|---|---|---|
| Text written for longer than 7 days before saving. A draft needs **every** field (E-7), so an unfinished one cannot be saved | safe | **picture lost** | **picture lost** |
| In two articles, one drops it | safe | safe | safe if both saves record it |
| Removed, saved, put back after 7 days | safe | **lost** | **lost** |
| List and renderer must agree | nothing to agree on | a search in the raw text **misses** what the renderer accepts: **measured**, `/media/article-body/&#97;aa…` renders as the picture. Only parsing every article is exact | a second copy of a fact the text states |
| One unused test picture and no other | nothing happens | its own directory: the empty-list guard stops the **whole** sweep daily (`SweepMediaCommand.php:73`) | the same |
| Cost | about 0.4 MB a picture for good (docs/infrastructure.md's estimate) | a query or parser, and its tests | a value object, a column, a migration, a type |

One admin uploads. 250 forgotten pictures are about 100 MB. **Keeping can be undone, deleting cannot**: a sweep can be added in any later month and will find every file. The box was
85 % full on 2026-12-26, but listing photos fill it far faster, and `disk.low` in `/health/ready` already watches it.

*Its own directory, not `articles`*, for a second reason: `SetHeaderImageHandler` discards a replaced header image **at once** (`src/Application/Editorial/Handler/SetHeaderImageHandler.php:77-79`),
without asking whether a text shows it. With two directories a header image's URL pasted into a text is simply not a body picture, and the preview shows that immediately.

*A picture that must go* (a request, a wrong upload) is removed from the text and then deleted by hand, two files by key: one paragraph in the runbook. A sweep would not serve this either: it waits 7 days.

**D2. No Domain and no Application change: no command, handler or port.** An upload changes no aggregate, and nothing inside the hexagon would call the port. This is ADR-0041 d.6's reasoning for Markdown and
ADR-0038's for `MapPort`. `Article` cannot own a rule about pictures, because it does not read its text (`ArticleText.php`). The one rule an upload has, a good description, is `AltText`'s (E-16), and the
controller asks it directly, as `slugFor()` asks `ArticleTitle` (`ArticleAdminController.php`). *Rejected:* `AddBodyPicture` + handler + port: a pass-through of three files that decides nothing. ADR-0046 d.2 says
"each context states its own port", so this is written down as an amendment (D9, Q2).

**D3. One route, one HTML answer, no JSON.** `POST /admin/articles/pictures` (`admin_article_picture`), without an article id, so a new article can use it. Its own route because over `post_max_size` every form a page
handles counts as submitted (`.claude/rules/media.md`).

- It answers a small admin page: **200** with the snippet and the picture, or **422** with one sentence. The script reads that page, a person without the script sees it. One rendering, and the server is not told who
  asks (ADR-0028 d.2, d.6; multi-file-upload's D1).
- *200 and not 303:* there is no stored thing to redirect to, and carrying the description through the session or a URL would be state for nothing. Reloading uploads again: one unused picture.
- *CSRF:* a Symfony form, session-backed as everywhere, which also gives "too large" instead of a token error for an oversized POST. `ROLE_ADMIN` by the class attribute and `^/admin(/|$)`.
- *Limits:* `MediaStore`'s, unchanged. No limiter: only admins, as for the header image.
- Order: form errors → no file → `AltText` → decode. The slow step is last.

**D4. The server writes the snippet.** Escaping lives in one PHP method, next to the URL pattern: a backslash before each backslash, square bracket, `*`, `_`, backtick, `<` and `&`, which CommonMark reads as the plain character. **Measured:** about 40,000 random
descriptions made of Markdown and HTML special characters came back unchanged through the renderer. The script only inserts the string.

**D5. What renders** (E-13). `ImageAsAltTextRenderer` becomes `ArticleImageRenderer`, still registered above core's renderer, so core's `<img>` stays unreachable:

1. The **parsed** URL must match `^/media/article-body/([0-9a-f]{32})-large\.webp$` (with `D`), or the alt text is rendered exactly as today. One spelling only: no absolute URL of ours, no `-thumb`, no query.
2. The file's header is read: `MediaStore::sizeOf()` = `@getimagesize()`. That one call answers "does it exist?" **and** gives the true `width` and `height`. No image → alt text. **Measured: 7 µs** per picture
   (dev container, file in the page cache).
3. The tag is built by `HtmlElement`, which escapes every value. `src` is built again from the key by `MediaStore::path()`; nothing of the URL in the text is copied.

- *Width and height* are needed so that the page does not jump. In the URL or the title they could be edited and be wrong; in a table they would need the row D1 avoids.
- *Alt* is collected from the text nodes, skipping raw HTML (`HtmlInline`): core's own method would print a stripped `<b>` in the attribute. An empty alt renders `alt=""`: valid, "decoration". Only an upload insists
  on a description.
- *`loading="lazy"`*, native; the header image above the text stays eager. *No `srcset`:* 400 and 1600 px are too far apart to help a 42rem column. *Title* is dropped, as today.
- Our picture inside a link or inside a foreign image's alt text renders normally. In a code block it is code.
- Existing texts cannot change: nothing was ever stored in `article-body/`.

**D6. Without JavaScript the form opens the answer in a new tab** (`target="_blank"`). Native, and the unsaved text in the editor survives, which the header image's form cannot say of itself. The page says: copy this into
your text, then close this tab.

**D7. The script** (`article_picture_controller.js`, lazy, about 60 lines, no dependency). A controller around the article form and the picture form:

- *Connect:* `setSelectionRange(end, end)` once, so an untouched text gets the picture at its end and not before its first word.
- *Submit:* native `required` has already asked for the file and the description, so no dialog is needed. `preventDefault()`, ignore a second press, say "Adding the picture…", `fetch` the form's action with its `FormData`, parse the page.
- *Snippet found:* focus the text, collapse the selection to its end, `document.execCommand('insertText', false, snippet)`; if it returns `false`, `setRangeText()` and an `input` event. **`execCommand` is deprecated and chosen on
  purpose**: it is the only insertion that joins the browser's undo history; `setRangeText()` breaks it. Then reset the picture form and say "Picture added to the text."
- *Refusal found:* its sentence as `textContent`. The file and description stay.
- *Neither* (login page, 413, 500, no network): "No picture was added. Check your connection, that the file is at most 10 MB, and (in another tab) that you are still signed in." No retry by itself, and trying again is harmless.
- The status is one `role="status"` paragraph beside the button. Exactly the snippet is inserted, without blank lines around it; the help text says "on a line of its own".

**D8. Readers of the text.** Exactly one: `templates/editorial/_article.html.twig:14`, used by the public page and the admin preview (**read**; `EditorialIsolationTest::testTheBodyIsOutputOnlyThrough…` pins it).
Description, `og:description` and the lists use the lede. There is no feed, sitemap, excerpt, full-text index or email with article text.

**D9. ADRs: two dated amendments, no new ADR, no Constitution change.**

| ADR | What changes |
|---|---|
| **0046** | d.2: a body picture has no port (no caller inside). d.3: it is a value of nothing. d.7: no row names it, so "files before the row" does not apply. d.8: `article-body` is unclaimed **on purpose** (M-6), and why its promise of clean-up does not cover it |
| **0041** | d.6 and the amendment of 2026-12-25 ("pictures in the text are still rendered as their alt text"): our own body pictures render. d.9 ("JS-free"): one enhancement, and it still works without |

The roadmap's shared sentence "a daily job removes files nothing refers to after 7 days" gets the exception too.

## Domain layer

**No change in behaviour.** Aggregate `Article`; value objects reused: `AltText`; events: none; ports: none. Two docblocks say "no image" and become untrue: `ArticleText` and `InvalidHeaderImage` (its three refusal
sentences now serve both kinds of picture; a second copy of them would be worse than the name).

## Application layer

**No change** (D2).

## Infrastructure layer

- `Media/MediaStore::sizeOf(string $directory, string $key): ?array{int, int}`: the large file's width and height, null when there is no readable image. It names no context (`MediaIsolationTest`).
- `Editorial/Media/BodyPictures` (final readonly, over `MediaStore`), the one place that knows the directory, the URL pattern and the snippet:

  ```php
  /** @throws InvalidHeaderImage */
  public function keep(string $uploadedFile): string;                  // the URL path
  public static function markdown(string $path, AltText $alt): string; // the snippet
  /** @return array{src: string, width: int, height: int}|null */
  public function find(string $url): ?array;
  ```

  **It does not implement `MediaReferences`, and its docblock says why.** The `match` from `UnusableUpload` to sentences is now in `ArticleImages::keep()`; it becomes one method both use.
- `Editorial/Presentation/ArticleImageRenderer` replaces `ImageAsAltTextRenderer`; `ArticleMarkdown` takes `BodyPictures` (autowired).
- `Editorial/Form/ArticleBodyPictureFormType`: `article_body_picture_form[file|alt|_token]`, both required, `alt` with `trim: false`; no other constraint, the value object is the bound.
- `ArticleAdminController::picture()`; the form is passed to the new and edit pages with an explicit `action`.
- Templates: `editorial/admin/picture.html.twig` (the answer, on the admin layout); `editorial/_picture_form.html.twig` (the section, without Tailwind classes: it is outside `editorial/admin/`, where `AdminLayoutTest` wants every file to extend
  the layout); the wrapper in `new` and `edit`; `attr` on the form type's `text` field as the script's target.
- SCSS: only if the hand check asks for it. `_base.scss:83` already has `max-width: 100%; height: auto`, and Tailwind's reset does the same in the preview.
- `docker/php/Dockerfile` `ls` line and a pattern in `deploy.yml`'s `/places` loop. nginx is unchanged (`/media/` serves any directory). There is no CSP (**read**). `make media.dump` archives the whole volume.

## Interface boundary & input contract

| Route | Accepts | Answers |
|---|---|---|
| `POST /admin/articles/pictures` | multipart `article_body_picture_form[file, alt, _token]` | 200 · 422 · 302 to `/login` · 403 (not an admin) · 405 (GET) |
| `GET /media/article-body/{key}-{large\|thumb}.webp` | nginx only | 200 · 404 |

The script relies on, and AC-11 and the contract test pin: `[data-article-picture-snippet]` (its `value`) on a 200, `[data-article-picture-refusal]` (its text) on a 422, never both, neither on `/login`; and the
target on the text field.

## Data & migrations

None. **Deploy order is free**: no migration, setting or volume. A rollback shows alt text again.

## Test plan

- **Unit (no kernel):** `ArticleMarkdownTest` gets a real `BodyPictures` over a temporary directory. AC-1 to AC-5, and the round trip AC-7 with a fixed list.
- **Integration:** `MediaStoreTest` for `sizeOf()`; `SweepMediaCommandTest` from the container (AC-20).
- **Functional:** new `ArticleBodyPictureTest`: AC-6, AC-8 to AC-11, AC-21, AC-22, with `ClearsMediaDir`, `ClearsRateLimiters` (login), tiny files (CI has the 2 MB limit), and the oversized POST as in `ArticleImageAdminTest`.
- **Changed on purpose:** `ArticleImageAdminTest.php:328` counts one file input on the edit page; now two, each in its own form.
- **Source scan:** `ArticlePictureScanTest`, `PhotoUploadScanTest`'s shape (lazy marker first, AC-19, AC-23).
- **By hand:** AC-12 to AC-18. As with the other controllers, the script has no automated test.
- **Mutations:** (a) the pattern without `^`; (b) without `$`; (c) `articles` accepted as directory; (d) the file check dropped; (e) core's alt method (raw HTML in alt); (f) `alt` or `src` built by hand without escaping;
  (g) the snippet without escaping; (h) `AltText` after `keep()`; (i) `BodyPictures` implements `MediaReferences`, with keys from the text; (j) the refusal answered with 200.

## Risks / open questions

1. **Unused pictures are never cleaned up** (D1). Bounded by one person's work, watched by the disk monitor.
2. **Existing, not made worse, worth its own fix:** a session ends after 1440 s without a request (`.claude/rules/http.md`) and there is no remember-me. An admin who writes for half an hour and then presses Save is sent to `/login`
   and loses the text. Longer articles with pictures make this likelier. Out of scope here.
3. **`execCommand` may go one day**: then the fallback inserts and only undo suffers.
4. **A picture is public from its upload**, by its unguessable URL, also for a draft (ADR-0046 d.9).
5. The answer can arrive while the admin types in another field; the focus then moves to the text. Rare (one to two seconds), accepted.
6. The restore rehearsal checks files that rows name, so it does not see body pictures. The runbook gets one line comparing their count in the archive with the volume.

Owner questions:

- **Q1.** Body pictures are **never deleted automatically**, against the roadmap's shared "removed after 7 days"? Default: **yes, keep them** (D1). The alternative, parsing every article's text in the sweep, is more code and can
  lose the pictures of a text that is saved late.
- **Q2.** **No port and no command** for the upload (D2), although every other picture has them? Default: **yes, none**. If you prefer the uniform shape for learning, it is three small files and no other change.

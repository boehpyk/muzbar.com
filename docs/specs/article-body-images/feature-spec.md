# Feature Spec: article-body-images

> The *what & why*. Disposable: it dies once the feature ships. Must not contradict the
> [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `article-body-images`, Phase 3 item **5i**: pictures inside an article's text.
- **Bounded context(s):** **`Editorial`**, Infrastructure only. No other context. The aggregate `Article` keeps every rule it has; the text
  is still one Markdown string.
- **Related PRD items:** none. Owner decision of 2026-12-25 ([roadmap](../../roadmap.md), *Images*).
- **Governing ADRs:** [0041](../../adr/0041-editorial-context-one-article-with-a-kind-frozen-first-published-date-and-slug-markdown-in-infrastructure.md) and
  [0046](../../adr/0046-images-files-in-a-volume-behind-a-port-per-context-processed-by-gd-in-the-request.md), **both amended** (plan D9);
  [0027](../../adr/0027-symfony-ux-under-assetmapper-live-component-renders-controller-writes.md) and
  [0028](../../adr/0028-search-page-enhanced-by-re-requesting-itself-the-url-is-the-state.md), applied. **No new ADR.**
- **Status:** Approved by the owner 2026-12-26, with Q1 and Q2 (plan) at their defaults
- **Date:** 2026-12-26

> **What this teaches.** (1) Not everything needs an aggregate or a port: a stored file that no rule depends on is not a domain fact.
> (2) When a delete cannot be undone and keeping costs cents, "never delete" can be the correct clean-up rule.

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Body picture** | A stored picture that an article's text may show, named only by the Markdown in that text | **header image** (`HeaderImage`, a value of `Article`) |
| **Description** | The alt text: what the picture shows, for someone who cannot see it | a caption (there is none) |
| **Snippet** | The Markdown the server answers with: `![description](/media/article-body/{key}-large.webp)` | the picture itself |

## User story

As the **admin**, I want **to put pictures between the paragraphs of an article**, so that a story can show the gear it talks about.

## In scope

- "Add a picture to the text" on **both** `/admin/articles/new` and `/admin/articles/{id}/edit`: a file, a description, a button.
- With JavaScript the snippet lands at the cursor. Without it, the answer opens in a new tab with the snippet to copy.
- The public page and the admin preview show our own body pictures. Every other image stays its alt text, as today.

## Non-goals (explicit, hold the line)

- A gallery or picture library, a list of uploaded pictures, resizing, alignment, captions, titles, `srcset`, drag and drop, paste from the clipboard, several files at once.
- Images from other sites, header images or listing photos inside the text.
- `og:image` from the text: the header image has that role.
- **Automatic deletion of body pictures** (plan D1, Q1).
- A rich-text editor, a live preview, autosave, a JavaScript test runner.
- Checking on save that a picture named in the text exists: the preview shows it.

## Rules

- **E-13, extended** (presentation, in Infrastructure): the only `<img>` an article's text can produce is a body picture of ours, whose URL has
  exactly the shape above and whose file exists. Its `src`, `width` and `height` are written by us, never copied from the text.
- **E-16, applied:** an upload needs a description of 1–200 characters on one line.
- **M-6, new:** the application never deletes a body picture. No row names it, so nobody can prove it is unused.

## Acceptance criteria (the Definition of Done checklist)

**[T]** is covered by PHPUnit, **[H]** is a hand check in a browser.

### What the text may show

- [x] **AC-1 [T]** `![A red guitar](/media/article-body/{key}-large.webp)` with its file stored as 120×80 renders exactly
      `<img src="/media/article-body/{key}-large.webp" alt="A red guitar" width="120" height="80" loading="lazy" />`, on the public page and in the admin preview.
- [x] **AC-2 [T]** Each of these renders as its alt text, with no `<img>`: another site's URL; `https://muzbar.com/media/article-body/…` and `//host/media/article-body/…`;
      `/media/articles/…` (a header image) and `/media/listings/…`; the `-thumb` file; a query string or fragment; `../` in the path; a key of 31 or 33 characters, in upper case or
      percent-encoded; `javascript:` and `data:` URLs.
- [x] **AC-3 [T]** A URL of the right shape whose file is missing, empty or not an image renders as its alt text: no `<img>`, no error, a 200 page.
- [x] **AC-4 [T]** Alt text: `![](…)` of ours gives `alt=""`; Markdown inside it is read as text (`![a *b*](…)` gives `alt="a b"`); raw HTML inside it vanishes
      (`![a <b>c</b>](…)` gives `alt="a c"`); `"`, `&` and `<` are escaped. A title (`![a](… "t")`) is dropped.
- [x] **AC-5 [T]** Everything else of E-13 is unchanged: every existing case of `ArticleMarkdownTest` passes with its expected output untouched, `article_markdown` is still the only
      `is_safe` filter, and `EditorialIsolationTest` passes unchanged.

### Uploading

- [x] **AC-6 [T]** `POST /admin/articles/pictures` with a valid JPEG, PNG or WebP and a description answers **200** with a page holding the snippet in a read-only field and the picture.
      Two files exist in `article-body/`. **No row of any table changed.**
- [x] **AC-7 [T]** The snippet, put in an article's text and rendered, gives one `<img>` whose `alt` is exactly the description, also for descriptions containing
      a backslash, square or round brackets, `*`, `_`, a backtick, `<`, `>`, `&`, `!`, `"`, `&amp;` or `<b>`.
- [x] **AC-8 [T]** Refusals answer **422** with one sentence and no snippet, and store no file:

      | Case | Sentence |
      |---|---|
      | No file, or a POST without the form's fields | *Choose a picture.* |
      | Not JPEG, PNG or WebP; animated WebP; unreadable | *Use a JPEG, PNG or WebP picture. Animated pictures are not supported.* |
      | Over 10 MB / over 25 megapixels | the header image's two sentences |
      | POST over `post_max_size` | the form's own "too large" sentence, **not** a CSRF error |
      | Blank description | *Describe the picture.* |
      | Over 200 characters, or a line break or control character | *Describe the picture in 1–200 characters, on one line.* |
      | Bad CSRF token | the form's own sentence |

- [x] **AC-9 [T]** A bad description is refused **before** the picture is decoded.
- [x] **AC-10 [T]** Anonymous → redirect to `/login`; a signed-in member → 403; `GET` → 405. No file is stored in any of these.
- [x] **AC-11 [T]** The form is on the new and the edit page, outside the article form, with `target="_blank"`, a label for each field and both fields `required`. Saving an article
      sends no file. A 422 of the article form or of the header image still shows it.

### In the browser

- [x] **AC-12 [H]** With JavaScript: type, put the cursor in the middle, add a picture. The snippet appears at the cursor, nothing typed is lost, the focus is in the text with the
      cursor after the snippet, and the file and description fields are empty. No new tab opens. If text was selected, it is kept and the snippet follows it.
- [ ] **AC-13 [H]** Ctrl+Z after an insertion removes the snippet, and pressing it again goes on to undo what was typed before, in the order the browser keeps. Chromium has one
      history for the whole page, so a description typed after the text takes one press of its own. No typed text is lost. Chrome and Firefox.
- [x] **AC-14 [H]** On a page where the text was never touched, the snippet goes to the **end** of the text.
- [x] **AC-15 [H]** A refusal is shown next to the button; the file, the description and the article's text stay. A lost connection, an ended session and a file over nginx's 16 MB say
      that no picture was added and what to check. Pressing again is always safe.
- [ ] **AC-16 [H]** Keyboard only: choose, describe, add, go on typing. A screen reader hears "Adding…" and the result. No `alert()` and no `prompt()`. A second press while one is being sent does nothing.
- [x] **AC-17 [H]** Without JavaScript: the answer opens in a new tab with the picture and the snippet; the article page keeps its unsaved text.
- [x] **AC-18 [H]** On a phone-wide public page the picture stays inside the column, and the text does not jump while it loads.
- [x] **AC-19 [T]** The script writes no HTML from a string (`innerHTML`, `insertAdjacentHTML`, `outerHTML` do not occur).

### Files, and nothing else moved

- [x] **AC-20 [T]** (M-6) With body pictures 400 days old, named by no article at all, and one article with a header image, `muzbar:media:sweep` succeeds, deletes no body picture and still
      deletes an old orphan in `articles/`.
- [x] **AC-21 [T]** The same picture in two articles shows in both. After one of them drops it, or is a draft and is deleted, the files are still there; putting the snippet back shows it again.
- [x] **AC-22 [T]** Statement budgets are unchanged: an article page with body pictures runs exactly as many statements as without.
- [x] **AC-23 [T]** The Dockerfile `ls`-asserts the compiled controller and `deploy.yml` fetches it as JavaScript.
- [ ] **AC-24** `make check` is green twice in a row and in CI; mutations (a) to (j) are all caught.

## Failure contract

| Condition | Expected behaviour |
|---|---|
| The upload is refused (AC-8) | 422, one sentence, nothing stored, the editor untouched |
| Volume missing, read-only or full | 500, logged as today; what was written is removed again (`MediaStore::write()`). With JavaScript: "no picture was added" |
| The answer is lost after the picture was stored | Try again: one unused picture stays on the disk. Harmless, unlike a listing's photo |
| Uploaded, never inserted, or the article never saved | The files stay (M-6) |
| The text is saved weeks after the upload | The picture shows |
| Files lost (a restore without the media archive) | Alt text in its place; the page works |
| The session has ended | The upload is not made. Saving the article would be redirected to `/login` too: an **existing** hazard (plan, risk 2) |
| The script does not load | AC-17 |
| The previous image is deployed again | Body pictures become alt text; no data is lost |

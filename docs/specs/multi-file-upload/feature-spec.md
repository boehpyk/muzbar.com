# Feature Spec: multi-file-upload

> The *what & why*. Disposable: it dies once the feature ships. Must not contradict the
> [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `multi-file-upload`, Phase 3 item **5g**: choose several photos at once, for listings and places.
- **Bounded context(s):** **`Listing`** and **`Directory`**, seen only from their edit pages. **No Domain or Application change**:
  no new value object, event, port, command or route. The aggregates `Listing` (L-39) and `ServiceProvider` (D-26) keep the cap
  exactly as today; the browser only sends their existing form more than once.
- **Related PRD items:** US-1, US-3. Photos are owner decisions of 2026-12-25 ([roadmap](../../roadmap.md), *Images*).
- **Governing ADRs:** [0027](../../adr/0027-symfony-ux-under-assetmapper-live-component-renders-controller-writes.md),
  [0028](../../adr/0028-search-page-enhanced-by-re-requesting-itself-the-url-is-the-state.md),
  [0046](../../adr/0046-images-files-in-a-volume-behind-a-port-per-context-processed-by-gd-in-the-request.md),
  [0047](../../adr/0047-listing-photos-values-on-the-listing-changed-under-a-row-lock-erasure-deletes-files-first.md).
  **No new ADR** (plan D7).
- **Status:** Approved by the owner, 2026-12-26
- **Date:** 2026-12-26

> **What this teaches.** Hexagonal layers pay off when a feature needs none of them changed. The cap, the ownership and the
> conflict rule live in the aggregates and handlers, so a new way of sending photos cannot get them wrong.

## Ubiquitous language (this slice)

These are words of the page, not of the Domain.

| Term | Means | Not to be confused with |
|---|---|---|
| **Batch** | The files chosen in one go, sent one request each, one after the other | a bulk operation on the aggregate (there is none) |
| **Answer** | The edit page the browser ends on after one upload: its flash is about that file, its Photos section is the current truth | a JSON reply (there is none) |
| **Refused** | The server answered with an error flash; nothing was stored for this file | not sent, unconfirmed |
| **Not sent** | The browser never sent the file: it is too large, there is no room, or the batch stopped | refused |
| **Unconfirmed** | Sent, but no usable answer came back. The photo may or may not have been added | refused |

## User story

As a **seller** or a **studio or shop owner**, I want **to choose all my photos at once**, so that I do not repeat
"choose, add, wait for the page" five or ten times.

## In scope

- On `/sell/drafts/{id}/edit` and `/my-places/{id}/edit`, with JavaScript: the file field accepts several files; "Add photo" sends them in turn.
- Progress, and one line for each file that was not added, with its name and the reason.
- The new photos appear without reloading, so text typed in the form below is kept.
- Without JavaScript: exactly today's page and behaviour.

## Non-goals (explicit, hold the line)

- **Article header images** (one per article). **Drag ordering** (5h) and **article body images** (5i): nothing is built for them.
- Raising any limit: 10 MB a file, 12 MB a POST, 100 uploads a day, 5 and 10 photos stay.
- Parallel uploads, a percentage bar, a cancel button, previews before sending, drag-and-drop onto the page.
- Automatic retry, and detecting a photo uploaded twice. An upload is not idempotent.
- Uploading as soon as files are chosen: the button is still pressed.
- Remove and "Make cover" stay ordinary forms that reload the page.
- A JavaScript test runner.

## Acceptance criteria (the Definition of Done checklist)

"Both pages" means the listing's and the place's edit page. **[T]** is covered by PHPUnit, **[H]** is a hand check in a browser.

### With JavaScript

- [ ] **AC-1 [H] (in turn)** Choosing 3 valid photos and pressing "Add photo" once sends **3 POSTs to the existing upload route, one file each**, and
      each starts only after the previous answer has arrived. No other endpoint is called. One file goes the same way. Both pages.
- [ ] **AC-2 [H] (progress)** While a file is sent, the section shows `Adding 2 of 5: name.jpg`. At the end, `4 of 5 photos added.`
- [ ] **AC-3 [H] (the photos appear)** After the batch the section shows the new photos, their buttons and an empty file field that again accepts
      several files, **without a reload**. Text typed in the form below, before or during the batch, is still there. Photos stand in the order the
      browser lists the files; on an empty listing or place the first is the cover.
- [ ] **AC-4 [H] (one bad file in the middle)** Of 3 files with a text file second, the 1st and 3rd are added; one line reads the file's name and
      *Use a JPEG, PNG or WebP photo. Animated pictures are not supported.* The line stays until the next batch or a reload.
- [ ] **AC-5 [H] (past the cap)** A listing with 3 photos and a batch of 4: 2 added, and files 3 and 4 are each listed as *not sent: there is no room for it*
      **with no request made for them**. If the first file is refused, files 2 and 3 are the ones added.
- [ ] **AC-6 [H] (stale page)** The page shows 3 photos and another tab has filled the listing to 5. A batch of 3 makes **one** request, refused with
      *A listing can have at most 5 photos. Remove one first.*; the other two are not sent; the section now shows all 5.
- [ ] **AC-7 [H] (too large)** A file over 10 MB is listed by name, never sent, and the batch goes on.
- [ ] **AC-8 [H] (daily limit)** With 98 of 100 used and a batch of 4: 2 added, 2 refused with *You have added a lot of photos in the last 24 hours. Please try again later.*
- [ ] **AC-9 [H] (no usable answer)** With the network cut, the session ended, or the listing deleted in the middle of a batch: the batch **stops**. The file in question is
      listed as *not confirmed. Reload the page to see whether it was added*, the rest as not sent, and the photos already added are shown.
- [ ] **AC-10 [H] (leaving)** Leaving or submitting another form during a batch asks for confirmation (the browser's own dialog). Before and after a
      batch it does not. The section's own buttons cannot be pressed while a batch runs.
- [ ] **AC-11 [H] (accessible)** Choosing, sending and reading the result work with the keyboard alone. A screen reader hears the progress and
      each failed file as they happen. After the batch the focus is on the "Photos" heading, **unless** the person has moved it into another field.
- [x] **AC-12 [T] (names are text)** The script never writes HTML from a string (`innerHTML`, `insertAdjacentHTML`, `outerHTML` do not occur in it), so a file named `<img onerror=…>.jpg` is shown as typed.

### Without JavaScript, and the contract with the server

- [x] **AC-13 [T] (no JavaScript)** On both pages the served file input has **no `multiple`**, a label and its help text; the form posts to its route and answers 303 with a flash, as before.
      All existing photo tests pass unchanged except `PlacePhotoOwnerTest::testTheSectionAddsNoScript`, whose rule this slice changes on purpose.
- [x] **AC-14 [T] (one answer, one flash)** On both pages, following an upload's 303 gives a page with exactly **one** flash, about that upload, and the
      section's swappable part with the stored photos: for a success, a refused file and a full listing or place.
- [x] **AC-15 [T] (one page, a whole sequence)** With the token of **one** rendered page, 5 uploads to an empty listing and 10 to an empty place all succeed.
      The place's `version` rises by exactly 10 and no conflict flash appears. The answer to the last one contains **no upload form**.
- [x] **AC-16 [T] (signed out)** An upload without a session ends on `/login`, a page without the section's swappable part.
- [x] **AC-17 [T]** The size the script compares with equals `MediaStore::MAX_BYTES`.
- [ ] **AC-18 [T] (nothing else moved)** `src/src/` is unchanged. Deptrac clean, `make check` green twice in a row and in CI.
- [x] **AC-19 [T] (it reaches production)** The Dockerfile `ls`-asserts the compiled controller and `deploy.yml` fetches it as JavaScript.

## Failure contract

| Condition | Expected behaviour |
|---|---|
| A file is refused (type, pixels, unreadable) | Its name and the server's own sentence; the batch goes on |
| A file over 10 MB | Not sent, listed by name; the batch goes on. It would otherwise hit nginx's 413 above 16 MB, which can look like a dead network |
| No room left (now, or because another tab filled it) | Every remaining file is listed as not sent, without a request |
| Daily limit reached in the middle | Each remaining file is sent and refused with the limit's sentence, before any decoding (plan D4) |
| Place changed at the same moment by another tab or an admin | That file gets today's conflict sentence; the batch goes on. The batch never conflicts with itself |
| CSRF token no longer valid (signed in again in another tab) | That file is refused with the form's sentence; the next ones use the fresh token of the answer |
| Session expired, listing or place deleted, 413, 500 | No usable answer: that file is unconfirmed, the rest not sent. Reloading shows the login page, the 404 or the truth |
| Network failure or a file changed on disk since it was chosen | The same. **No retry**: the photo may have been stored and would be added twice |
| Another tab displays the flash first | The answer has no flash: unconfirmed, the batch stops. The section still shows the truth |
| The page is left in the middle | Photos already added stay; the one on its way may be added; the rest are not |
| The script does not load | Today's page: one file at a time |
| Double click on "Add photo" | One batch: the section cannot be operated while it runs |

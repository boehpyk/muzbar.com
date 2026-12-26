# Technical Plan: multi-file-upload

> The *how*. **Read** = found in the code on 2026-12-26. Nothing was run. Paths are relative to `src/` unless they start with `docker/` or `.github/`.

## What the upload routes answer today

`ListingPhotoController::add()` (`src/Infrastructure/Listing/Http/Controller/ListingPhotoController.php:52-84`) and `PlacePhotosController::add()`
(`src/Infrastructure/Directory/Http/Controller/PlacePhotosController.php:60-94`) answer almost everything with **303 to the edit page and one flash**. There is no 422 and no 429 here.
A `fetch` follows a 303 by itself and hands the script the final page: its status, its URL and its HTML.

| Outcome | Server | What `fetch` sees |
|---|---|---|
| Added | 303, flash *Photo added.* (`:81`, `:91`) | the edit page: `.flash-success` and the new list |
| Bad file, no file, file over 10 MB, POST over 12 MB | 303, error flash (`:63`, `:71`) | the edit page: `.flash-error` with the sentence |
| Full | 303, error flash (`:64`, `:72`) | the same, and the section has **no form** (`templates/_photo_manager.html.twig:34-38`) |
| Daily limit | 303, error flash (`:65`, `:73`) | `.flash-error` |
| Bad CSRF token | 303, error flash (a form error, `:142`) | `.flash-error`, and a form with a fresh token |
| Place version conflict | 303, error flash (`PlacePhotosController.php:86`) | `.flash-error` |
| Signed out | 302 to `/login` | 200, the login page, no Photos section |
| Not yours, unknown, deleted | 404 | 404, no Photos section |
| Over nginx's 16 MB (`docker/nginx/default.conf:120`) | 413 | 413, or a rejected `fetch` when nginx closes the connection first |
| Volume broken | 500 | 500, no Photos section |

**So no server change is needed.** Every outcome is either "a page with a flash and the Photos section" or "anything else".

## Decisions

**D1. The answer is the edit page itself; no JSON reply.** listing-photos' plan D13 expected 5g to add one. Not needed, because the 303 is already readable:

| | Read the page (chosen) | JSON reply |
|---|---|---|
| Server | nothing | a second answer in two controllers, and its tests |
| New photos on the page | in the same answer, with their buttons and tokens | another request, or a second renderer in JavaScript |
| Room left, fresh token | in the same answer | more fields |
| ADR-0028 d.2, d.6 | followed: the server does not know who asks | "a header-dependent render needs its own ADR" |
| Cost | one edit-page render per file, as without JavaScript | slightly less |

**Flashes do not pile up.** The session is saved while the 303 is being prepared (`vendor/symfony/http-kernel/EventListener/AbstractSessionListener.php:142`), and the page that `fetch` then loads displays, and so
consumes, that one flash (`templates/base.html.twig:66`). `redirect: 'manual'` would break this: the flashes would wait and all appear on the next page.

**D2. The files go in turn, with the same page's form.**

- *CSRF:* tokens are session-backed (`config/packages/csrf.yaml`) and live until the next sign-in (`vendor/symfony/security-http/Session/SessionAuthenticationStrategy.php:53-55`), so one token serves the batch. Each request
  still takes the form from the **latest** answer, so a token that did change costs one file, not all.
- *The place's `version`:* it is in no form, only in the mapping (`…/mapping/ServiceProvider.orm.xml:82`). `AddPhotoHandler` loads the place after storing the files
  (`src/Application/Directory/Handler/AddPhotoHandler.php:42-49`), so each upload reads the version the previous one wrote. A sequence cannot conflict with itself; only another tab or an admin can cause the flash.
- *Listings* have a row lock (`AddListingPhotoHandler.php:47-52`); in turn, nobody waits for it.

**D3. "Full" is read from the page, not counted.** The section shows an upload form only when there is room. So: **no form in the latest section → every remaining file is listed as not sent.** This needs no `max` value in the
template and no counting, and it is right on a stale page too: the first answer brings the current section. A stale page costs one request, refused before the limiter (`:64` comes before `:65`), so no token.
Room is judged when a file's turn comes, so a refused file leaves its place to the next one.

**D4. When the batch goes on, and when it stops.** One rule: **a page with a flash and a Photos section is an answer about this file, so go on. Anything else, or a rejected `fetch`, stops.**

- *Stopping matters because an upload is not idempotent* (`AddListingPhotoHandler.php:18`). After a lost answer the photo may be there, so the script says "not confirmed" and never retries.
- *The daily limit does not stop it.* To the script it is one more error flash. `ponytail:` at most 9 more uploads of ≤ 10 MB are sent only to be refused, for a member who has used 100 today; refused attempts cost no token and no
  decoding. Stopping would need a machine-readable mark in both controllers; add it if it ever happens to somebody.
- *Over 10 MB is checked in the browser*, with a constant equal to `MediaStore::MAX_BYTES` (`src/Infrastructure/Media/MediaStore.php:22`), pinned by a scan (the `pin_picker` precedent). Otherwise one 20 MB photo could end the
  batch as a false network failure. Nothing else is checked there: the server judges the bytes.

**D5. At the end, one swap of the section's inner part.** Not a reload: a reload loses the list of failed files and whatever is typed in the form below. The section gets a wrapper that is replaced, and a report that is not:

```
section[data-controller=photo-upload, data-action="submit->photo-upload#upload"]
├─ h2 "Photos" (tabindex -1)
├─ div[aria-live=polite]          survives: p (progress, summary) + ul (failed files)
└─ div[target=body]               replaced: intro, photos with their buttons, upload form or "full" sentence
```

- One swap at the end, not one per file: the buttons do not move under the pointer, and focus is handled once.
- During the batch the body is **`inert`** (native): no second batch, no "Remove" that would navigate away.
- `beforeunload` is registered for the batch only.
- The section's `submit` also receives the Remove and Make cover forms: a form without a file input is left to the browser.
- The report comes before the body, so reading on from the heading gives the result first. A plain polite region, not `role="status"`: that is atomic and would re-read the whole list at every step.
- Focus goes to the heading only if nothing else has it (`inert` drops it to `<body>`): somebody typing below is not interrupted.
- Success needs no line per file: the count and the pictures say it. Names and sentences are written with `textContent`.

**D6. `multiple` is set by the script** when a body connects (`bodyTargetConnected()`, for the first one and each swapped one, as `locateTargetConnected()` in `search_controller.js`). In the HTML it would lose photos silently without JavaScript:
the field's name is `…[file]`, not `…[file][]`, so PHP keeps only the last file, and ten photos would break the 12 MB POST limit anyway. Set by the script, it exists only while something can handle it.

**D7. No new ADR, no amendment.** This applies ADR-0027 (a lazy controller; the page's own POST writes) and ADR-0028 (re-request the page and swap a part; the server is not told). No accepted decision changes. The JSON reply would have needed one.

**D8. Progress is a count and a name**, not a percentage: `fetch` reports no upload progress, and `XMLHttpRequest` is the only thing that does. Files are ≤ 10 MB.

## Domain layer

**No change.** L-39 is owned by `Listing` (`Photos::MAX = 5`), D-26 by `ServiceProvider` (`Photos::MAX = 10`), each made true by its existing guard. No new value object, event or port.

## Application layer

**No change.** `AddListingPhoto` and `AddPhoto` run once per file. There is no "add many" command: with one decode of ~1.5 s per file it would need higher limits, and it would invent partial success.

## Infrastructure layer

- **PHP:** none. The two form types, controllers, routes and the limiter stay as they are.
- **Template:** `templates/_photo_manager.html.twig` only, which serves both pages: the attributes, the report and the wrapper of D5. **Its include contract does not change.**
- **JavaScript:** `assets/controllers/photo_upload_controller.js`, lazy, no dependency, about 80 lines. It knows no context and no route; it finds the file input by `input[type="file"]` (there is one per section).
- **SCSS:** a few lines in `assets/styles/_components.scss` for the report; long file names wrap (`overflow-wrap: anywhere`). The body while `inert` is dimmed.
- **Build guards:** one `ls` line in `docker/php/Dockerfile`, one pattern in `.github/workflows/deploy.yml`'s `/places` loop (every page's importmap names all lazy controllers, which is how the pin picker is checked).
- **Persistence, async, DI, external:** none.

The loop, in words:

1. Copy the chosen files to an array; empty the report; make the body `inert`; register `beforeunload`.
2. For each file: no form in the current body → *not sent*, next. Over 10 MB → *not sent*, next. Otherwise show the progress, build `FormData` from the current body's form, **`set()` the file input's name to this one file** (the field holds all of them), POST, parse the answer.
3. Answer has a body → it is the current one. It also has a flash → `.flash-error` is a line for this file, else it counts as added. No body or no flash → *not confirmed*, the remaining files *not sent*, stop.
4. Always (`finally`): remove `beforeunload` and `inert`, put the current body in the page, write the summary, set the focus.

## Interface boundary & input contract

The routes and fields are unchanged. The markup becomes a contract between the server and the script, and AC-13 to AC-16 pin it:

| The script relies on | Where |
|---|---|
| `[data-photo-upload-target="body"]` on the edit page, and on no other page an upload can end on | `_photo_manager.html.twig` |
| a form with `input[type="file"]` in it exactly when there is room | `_photo_manager.html.twig` |
| `.flash-success` or `.flash-error`, one per upload | `base.html.twig` |

## Data & migrations

None.

## Test plan

The repository has no JavaScript runner and this slice adds none (Constitution §3: Node-free). As for the search, map and pin controllers:

- **Functional (PHPUnit):** a new `PhotoUploadContractTest` for both pages: AC-13 to AC-16. It proves what the script relies on, not the script. `PlacePhotoOwnerTest::testTheSectionAddsNoScript` becomes "the only controller in the section
  is `photo-upload`, and there is still no inline script or handler".
- **Source scan:** `PhotoUploadScanTest`: lazy marker first in the file, AC-12, AC-17, AC-19. No scans of the loop's wording: they would only repeat the code.
- **By hand on dev:** AC-1 to AC-11 in Chrome with the network panel, and once in Firefox; a phone (several photos from the gallery, HEIC on an iPhone); a screen reader; JavaScript off. This is where the loop is really tested, so each result is **recorded in the task list**.
- **Mutations of the template:** (a) `multiple` in the HTML; (b) the wrapper removed; (c) the upload form shown when full; (d) the report inside the wrapper (add an assertion for it).

## Risks / open questions

1. The loop has no automated test. It is small, it can break no invariant, and its failure mode is a wrong message, not wrong data. A browser runner is its own decision.
2. A flash of something the same person does in another tab at the same second could be shown for the wrong file. The photo list is still right. Accepted.
3. Renaming the flash classes or the wrapper would break the script. AC-14 is the guard.
4. Batches fill the disk faster, but not further: every cap stays. Watch `disk` in `/health/ready`.

Owner questions, all three **answered with the default** (approved 2026-12-26):

- **Q1.** No JSON reply, although listing-photos' approved plan expected one? Default: **yes, no JSON** (D1).
- **Q2.** Progress as "Adding 2 of 5: name.jpg" instead of a percentage bar? Default: **yes** (D8).
- **Q3.** When more files are chosen than fit, add those that fit, in order, and name the rest, instead of asking before anything is sent? Default: **yes** (D3).

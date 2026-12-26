# Task List: multi-file-upload

> One commit each on `feature/multi-file-upload`, reviewable in under five minutes, `make check` before each. The agent is in brackets.

## Domain, Application
- [x] None. Checked in the code: no invariant, command, handler or port changes (plan D2, D3).

## Infrastructure and UI [symfony-dev]
- [x] T1: `_photo_manager.html.twig`: controller and action on the section, `tabindex="-1"` on the heading, the live report, the `body` wrapper (plan D5). No visible change.
      **With it**, `PlacePhotoOwnerTest::testTheSectionAddsNoScript` gets its new rule [qa], or the build is red.
- [x] T2: `photo_upload_controller.js` (plan D2 to D6). The docblock states: why the answer is a page, why there is no retry, why `multiple` is set here, the `ponytail:` note on the daily limit.
- [x] T3: SCSS for the report and the `inert` body.
- [x] T4 [devops]: the Dockerfile `ls` line and the `deploy.yml` pattern (AC-19).

## Tests [qa]
- [x] T5: `PhotoUploadContractTest`, both pages (AC-13 to AC-16), with mutations (a) to (d).
- [x] T6: `PhotoUploadScanTest` (AC-12, AC-17, AC-19). Suite twice (AC-18): green both times, 5202 tests; CI still to run.

## Close
- [ ] T7 [owner + devops]: hand checks on dev, AC-1 to AC-11; Chrome and Firefox, a phone, a screen reader, JavaScript off. Write each result here.
- [x] T8: docs.
      `.claude/rules/frontend.md`: the script reads the flash and the `body` wrapper, so renaming either breaks it silently; `multiple` never goes in the HTML.
      `.claude/rules/media.md`: several files are several requests; an upload is never retried.
      `docs/roadmap.md`: tick 5g. `CLAUDE.md`: status "Images are in progress (5h–5i left)". `docs/history.md`: the slice's story.
      `FORboehpyk.md`: the page was already the answer; why "not confirmed" is more honest than "failed"; a feature that needed no Domain change.
- [ ] T9: `/verify` → reviewer PASS (2026-12-26); AC-1 to AC-11 wait for T7, AC-18 for CI.
- [ ] T10 [owner]: deploy (no migration, no new setting); add several photos at once to a real listing and a real place.

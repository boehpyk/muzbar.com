# Task List: gear-reference

> One commit each, reviewable in under five minutes, `make check` before each. S1 and S2 built 2026-12-25
> in one go; S3 built 2026-12-25 (T34: deploy open). Three slices, three PRs; S2 and S3 can swap.

- [x] T0: ADR-0045 with its amendments (0017, 0019, 0027, 0041; 0021 and 0031 belong to S3) and the Constitution §4 row.

## S1: the list

### Domain
- [x] T1: `MatchKey` + unit test (AC-1, pinned literals).
- [x] T2: `GearName`, `InvalidGearName` + test (AC-2).
- [x] T3: `GearBrandId`, `GearModelId`, their exceptions, `UuidIdShapeTest`'s ring.
- [x] T4: `GearBrand`, `GearModel`, `GearNotDeletable` + tests (G-5, G-6; G-7 in S3).
- [x] T5: the two repository ports, `GearNameTaken`, `GearNotFound`.

### Application
- [x] T6: add and rename handlers (four).
- [x] T7: delete handlers (two).

### Infrastructure
- [x] T8: DBAL types, XML mappings, migration; `make migration.make` empty afterwards; both tables in
      `HOLDS_NO_PERSON` (AC-20).
- [x] T9: Doctrine repositories; persistence, uniqueness and race tests (AC-3, AC-4).
- [x] T10: `DbalGear` admin reads.
- [x] T11: `GearAdminController`, templates, menu link (AC-3…AC-7).
- [x] T12: `DbalAttributeSchema::gearAttributes()` + the two code constants + test; `AttributeCode`'s docblock (plan D5).
- [x] T13: the unmatched page (AC-8).
- [x] T14: `ImportGearCommand` + test (AC-9).
- [ ] T15: `scripts/legacy/gear-reference.py`; generate the CSV (built as `mkgear.py`, outside the repo; plan D11). The brands CSV
      is final (2026-12-24); **the owner reviews the output.**

### Close
- [x] T16: `EditorialIsolationTest` additions (AC-19); S1 mutations (a)–(k), with (i)'s G-7 half in S3.
- [x] T17: docs: infrastructure runbook (import), CLAUDE.md, FORboehpyk.md, the roadmap edits. `/verify`.
      Deploy: migrate, dry run, import, read the unmatched page.

## S2: seller suggestions

- [x] T18: `DbalGear::modelNamesFor()` + test.
- [x] T19: `ListingFormBuilder`: `code` in the rows, `modelSuggestions()` + test.
- [x] T20: `ListingFormType` (Brand's `data-action`, Model's `list`), the template's `<datalist>`, `SellController`
      and `ListingForm` passing the names (AC-10…AC-12).
- [x] T21: component, sell and edit tests with a `model` attribute; budgets; mutations (l)–(n).
- [x] T22: hand-check in Chromium: brand change, typing at once in Model, JS off, a published listing. Docs, `/verify`.

## S3: articles and listings

### Domain and Application
- [x] T23: `Subjects`, `TooManySubjects` + test (G-8).
- [x] T24: `Article::draft()`/`revise()` take `Subjects`; both commands and handlers with `UnknownGear`; every
      caller and `ArticleFactory` in the same commit.
- [x] T25: `anyAboutBrand()`/`anyAboutModel()` in the port and the delete handlers (AC-17).

### Infrastructure
- [x] T26: `SubjectsType`, mapping, migration, the adapter's new methods. **Lands together with T24–T25** if a
      commit in between would not boot.
- [x] T27: `DbalGear::subjectsOf()` and `resolve()`; the About field on both forms (AC-16).
- [x] T28: `DbalGear::articlesAbout()` + test (model first, else brand, published only).
- [x] T29: the listing page section (AC-13, AC-14, AC-18).
- [x] T30: `DbalSellerDrafts::liveWithBrand()` and the shared `LIVE` constant + test.
- [x] T31: `ListingsForArticle`, the article page section (AC-15, AC-18).
- [x] T32: SCSS for the two asides.

### Close
- [x] T33: S3 mutations (i), (o)–(u); full suite twice; CI-mode run (AC-21).
- [ ] T34: docs as in T17, `/verify`. Deploy: **migrate before the code**.

# ADR-0045: Gear reference — a curated brand and model list in Editorial, matched by name on read

- **Status:** Accepted
- **Date:** 2026-12-25
- **Established by** the `gear-reference` slices S1 and S2 ([spec](../specs/gear-reference/feature-spec.md);
  [plan](../specs/gear-reference/technical-plan.md)). S3 (articles and listings) builds on it.
- **Amends** ADR-0017, ADR-0019, ADR-0027 and ADR-0041.

## Context

Brand is a choice attribute with one option list per root category; Model is free text, because 81 % of
the old site's models appear in a single offer. Nothing said which model belongs to which brand.

## Decision

1. **Editorial owns the list**: `GearBrand` and `GearModel`, in `editorial_gear_brand` and
   `editorial_gear_model`. A gear brand exists once; Catalog's Brand *option* exists once per root. Two
   meanings, two contexts, no id shared and no port.
2. **Two aggregates.** A brand can have hundreds of models and articles will point at one, so a model is
   not a part (ADR-0017's test). `GearBrand::newModel()` is the factory; a model never changes brand.
3. **Joined by name, on read, never stored on a listing.** Adding a model later therefore reaches old
   listings with no backfill. "Same name" has one definition, `MatchKey`: Unicode-composed (NFC), lower-case,
   then only letters, digits, `+` and `#`. It is folded in PHP only; a scan refuses a second fold in PHP and
   any character-stripping SQL function, because a SQL copy would drift.
4. **The key is persisted**, under unique indexes (brand; model within its brand). Changing the rule
   needs a backfill in the same PR; tests pin literals. The handlers' pre-check gives the clean refusal.
5. **Brand and Model are found by attribute code** (`brand` choice, `model` text) on each read. Codes are
   editable, so this bends "never reference by code": nothing is *stored*, a recode only switches the
   suggestions off, and `/admin/gear/unmatched` names each root category that lacks either.
6. **Suggestions are a native `<datalist>`** rendered by the listing form's existing morph. They never
   restrict or judge the text.
7. **The list is loaded by a command from a reviewed CSV**, one transaction, dry run = the real run rolled
   back. The file stays out of the repository, like the brand and category files.

## Consequences

- Names drift apart silently when an option or a gear brand is renamed; the unmatched page is the guard.
- No aliases (*Strat*), no fuzzy match; a Cyrillic look-alike letter does not match. Accepted.
- The listing form reads both tables: **migrate before or with the code**.
- Neither table holds personal data.

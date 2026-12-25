---
paths:
  - "src/src/*/Catalog/**"
  - "src/templates/catalog/**"
  - "src/tests/**/Catalog/**"
---

# Catalog: tree, attributes, C-rules

- **Delete guards accrete in `DeleteCategoryHandler`**, under the lock, in order: C-7 (children),
  then C-13 (defines attributes → `CategoryHasAttributes`). Every future thing that hangs off a
  category (listings, saved searches) adds its guard there, never a cascade.
- **Persist `CategoryId`, never a slug or path.** Slugs and paths change on rename and move; the id
  never does. Depth, path and lineage are derived, never stored.
- **C-21 has three doors — define, recode, move — and no index** (ADR-0018). A code is unique along
  every branch (ancestors + descendants; siblings may share). **Any new write that changes an
  attribute code or a category's parent** (an import, a "merge categories" tool) must read the branch
  codes (`lineageOf()->ids()` + `descendantsOf()` → `codesDefinedOn()`) **under the lock** and hand
  them to the aggregate, and get a `CategoryTreeLockTest` case. Nothing else will catch a fourth door.
  The move is also the **second accretion point** (after `DeleteCategoryHandler`): Listing's move
  guard (C-24) sits in `EditCategoryHandler`, beside C-21. **Restore is not a fourth door only because
  archived names stay reserved** (C-29) — see the archive footguns.
- **The effective schema is derived, never stored** (C-22). Its only computation today is
  `DbalAttributeSchema::effectiveFor()` (one bounded recursive query). No schema cache, no
  `category_attribute` table, no `jsonb` copy: a define on a parent and a move each stay one row.
- **`AttributeFactory` bypasses C-21** — it hands every constructor `AttributeCodes::none()`. A test
  that needs a lawful tree must build it in an order that respects C-21, or the factory hides the
  refusal it is testing. Its **default category does not exist** (no FK): any recode now reads that
  category's lineage and throws `CategoryNotFound`, and the edit page's "Changes apply to …" sentence
  silently disappears (it looks the name up tolerantly). Build with `->inCategory($category)` whenever
  the category matters.
- **Symfony's default `slugger` maps `&` to `and`** (and follows the request locale), so
  `"Bass & Guitars"` became `bass-and-guitars`. `CategorySlugDeriver` gets its own
  `AsciiSlugger('en', [])` in `services.yaml`; do not "simplify" it to the framework service.

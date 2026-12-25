---
paths:
  - "src/src/*/Catalog/**"
  - "src/src/*/Listing/**"
  - "src/src/*/Search/**"
  - "src/src/Infrastructure/*/Integration/**"
  - "src/tests/**/Catalog/**"
  - "src/tests/**/Listing/**"
---

# Catalog ↔ Listing ↔ Search: ports, locks, archive and dormant values, money

- **The tree lock has a shared mode**: `PostgresCategoryTreeLock::sharedly()`, reached by Listing as
  `Categories::holdSteady()`. Shared conflicts with exclusive only, so sellers never queue behind
  each other. **Watch item:** every new write that files a listing (an import, a bulk re-file, the
  wizard) goes through `holdSteady()`; every new Catalog write that can turn a leaf into a branch
  reads `CategoryUsage::hasListings()` under `exclusively()`, and gets a `CategoryTreeLockTest` case.
- **`Categories::schemaOf()` is the effective schema in Listing's words** (ids, kinds, option ids,
  bounds — no labels): a **fact, true only inside `holdSteady()`**, never stored. The edit *form* is
  built from Catalog's admin read model (`effectiveFor()` + `optionsFor()`) instead — a UI crossing
  like `DbalCategoryOutline`; the POST re-reads the fact under the lock and a drift only refuses.
- **`AttributeUsage` is Catalog's second port into Listing** (`isInUse()`, `isOptionInUse()`, adapter
  `ListingAttributeUsage`). It backs C-25 (attribute delete) and C-26 (option remove, after C-18) —
  which now guard **hard** delete only (Archive is the in-use path, ADR-0022) and count **every**
  stored value, dormant included: the rule is "every value names a row that exists". **C-27 is
  retired** with `CategoryUsage::hasAttributeValues()` (deleted): a move with values is allowed, and
  the move order is C-4 → C-5 → C-21 → C-24. **Watch items:** values are written only inside
  `holdSteady()`, after `schemaOf()`; any new Catalog write that hard-deletes an attribute or option
  reads the matching usage under `exclusively()` and gets a `CategoryTreeLockTest` case.
- **`ListingFactory` bypasses L-2** — it hands `draft()` `CategoryStatus::Leaf`, and its default
  category does not exist. Build with `->inCategory($leaf)`, in an order that keeps it on a leaf.
  **`withValues()` also skips L-9's "in force" half** — it builds the schema from the attributes it
  is given, not the category's lineage, so a fixture can hold a value no seller could enter.
  **`ListingFactory::published()` / `->withdrawn()` go through the aggregate** (`publish()` against
  a schema built from the category's real lineage, `required` included, then `withdraw()`), save
  through the repository **and release the events** — nobody dispatches them, so a leftover would
  surface later as a phantom. L-13 applies: give `withValues()` every required attribute, or the
  fixture throws. L-2 is still bypassed (`publish()` is handed `Leaf`).
- **Catalog's guards are status-blind, on purpose** (ADR-0021 d.9): C-23…C-26 count listings of
  **every** status. A withdrawn listing can be published again and a draft can be published, so both
  must stay on a leaf with values that mean something. **Never add a `status` filter to
  `ListingCategoryUsage`/`ListingAttributeUsage`** — mutation (m) and `StatusBlindGuardsTest` bite.
- **The public listing page is the fifth crossing** — a UI read of Catalog's read model
  (`DbalCategoryOutline`, `effectiveFor()`, and `DbalAttributeSchema::optionLabels()`, which loads
  only the stored option ids — never `optionsFor()`, a 5 000-entry Brand list to label one value).
  3 queries without values, ≤ 5 with, ≤ 6 when a Brand is shown (its articles, ADR-0045).
- **`ListingIsolationTest` admits `App\Domain\Shared`** (`RecordsEvents`, `DomainEvent`, `Clock`,
  `DomainEventDispatcher`) — the shared kernel is not a bounded context. Widened by the first Listing
  event; listing-publish's AC-7 ("unchanged") was wrong in that one respect. Admit nothing else.
- **Money is integer minor units, never a float** — `Price::fromDecimal(string, Currency)` parses
  with string and integer arithmetic; `PriceTest` scans the source for `float`. Never `MoneyType`.
- **Dormant values are kept by revise and dropped by re-file — never "clean them up"** (L-17,
  ADR-0022). A value whose attribute is archived or left the lineage is what makes restore and an
  undone move lossless. A sweep, a "drop on save" or a `dormant` flag column is a new owner decision
  (retroactive, C-22), not a tidy-up. They block hard delete of their attribute (C-25 counts them).
- **Archived names stay reserved, so restore takes no facts.** `codesDefinedOn()`, `isLabelTaken()`,
  `existsForCategory()` and both unique indexes read archived rows **on purpose** (C-29). Freeing a
  name (a filter there, a partial index) turns restore into a fourth door to C-21 and C-17: it must
  then read the branch under the lock and get a `CategoryTreeLockTest` case.
- **Active-only is the default read; `optionLabels()` deliberately is not.** `schemaOf()` and
  `effectiveFor()` drop archived attributes and options — `schemaOf()` in its **JOIN** conditions, so
  a choice whose options are all archived is an empty rule, not a vanished one. `optionLabels()`
  labels any stored id, so a **stale** "Brand: Fender" stays on the public page. Archived rows are
  read only by name: `archivedDefinedOn()`, `find()`/`optionsOf()`' `archivedAt`, `optionsFor(…, keep)`.
- **C-18 counts active options: `countActiveForAttribute()`** (renamed from `countForAttribute()` —
  a port method whose meaning narrows changes its name). Asked whenever an *active* option leaves the
  active set, by archive or delete; deleting an archived option never meets it.
- **`keep` takes the *choice* attributes' stored values only.** The seller edit page passes them to
  `optionsFor(…, keep)` so a stale option renders selected. Any other value is wrong there twice: a
  non-uuid text in `id IN (…)` is a uuid cast error → 500, and a uuid-shaped one (an archived
  option's id typed into a text field) would put that option onto the choice select.
  `SellController::detailsSchema()` builds `keep` from the choice rows — do not widen it.
- **Every facet/search query must filter archived rows** (plan Risk 3). A naive `GROUP BY option_id`
  over `listing_attribute_value` counts dormant and stale values and archived attributes. Scope to the
  subtree + `status = 'published'`, active-schema attributes only, join options
  `AND archived_at IS NULL` — and take the `EXPLAIN` on **that** query.

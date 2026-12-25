---
paths:
  - "src/src/Infrastructure/**/Persistence/**"
  - "src/migrations/**"
  - "src/config/packages/doctrine*.yaml"
  - "src/src/Infrastructure/**/Controller/**"
---

# Doctrine, DBAL and read models

- **A unique violation during `flush()` closes the EntityManager.** The category forms therefore
  re-render from `DbalCategoryOutline` (DBAL), never through the EM — and the attribute admin from
  `DbalAttributeSchema`, with every option action redirecting (303) so the next page gets a fresh EM. For the same reason
  `PostgresCategoryTreeLock` uses DBAL `transactional()` + `EntityManager::clear()` on failure, **not**
  `wrapInTransaction()` — which closes the EM on *any* throwable, so a plain domain refusal (a cycle)
  would leave the request holding a dead EM.
- **Partial-index `where` must be written in PostgreSQL's normalised form** — `(parent_id IS NULL)`,
  parenthesised. Written as `parent_id IS NULL`, every `make migration.make` re-diffs the index as a
  DROP/CREATE. Proved by flipping it.
- **No expression indexes — DBAL re-diffs them forever; store the normalised form instead.**
  `lower(label)` cannot be declared in a mapping, and DBAL's introspection reads an expression column
  (`attnum = 0`) back as a different index, so no spelling fixes it (generated columns and `citext`
  are no better). Case-insensitive uniqueness is a persisted `label_key` = `AttributeLabel::key()`,
  set by the aggregate together with the label, under a plain unique index. `key()` is the one
  definition of "same label" for both the pre-check and the column.
- **phpstan cannot intersect array shapes**, so a read model that adds columns gets its **own**
  `@phpstan-type` rather than widening a shared one: `effectiveFor()` returns `EffectiveRow`, and
  `AttributeRow` stays as `find()` returns it (which has no lineage to report).
- **A Doctrine mapping block scans its `dir` recursively and reads a subdirectory as a namespace
  segment.** `mapping/embeddable/Price.orm.xml` would map `…\Entity\embeddable\Price`, so the
  `Price` embeddable has its own block (`ListingValueObjects`) over a **sibling** `embeddable/` dir.
- **`@phpstan-import-type` fails `deptrac --fail-on-uncovered`** — Deptrac reads the imported alias as
  a class in the importing namespace. Spell the array shape out instead (`LeafCategoryChoices`).
- **PDO hands a PostgreSQL array back as a `{…}` string.** `schemaOf()` aggregates option ids with
  `array_to_json(array_agg(…))` and decodes JSON; do the same for any new array column in a read.

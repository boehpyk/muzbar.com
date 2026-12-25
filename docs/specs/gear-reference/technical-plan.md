# Technical Plan: gear-reference

> The *how*. Three slices, each deployable: **S1** list + admin + import · **S2** seller suggestions ·
> **S3** article subjects and the two public sections.

## Decisions

**D1. `Editorial` owns the list (Q1).**

| | Fits | Cost |
|---|---|---|
| **Editorial** (chosen) | The admin curates articles and the gear they are about. Subjects and G-7 stay inside one context; the listing page needs one statement (names → articles) | "Editorial" now covers reference data; §4's row is reworded |
| New `Gear` | The purest name | A port from Editorial (do these ids exist?), one back (is this linked?), two integration adapters, and one more statement on the listing page |
| Catalog | It already has brands | Two meanings of "brand" in one language, and Catalog's rule that every write takes the tree lock, for rows unrelated to the tree |

Leaving later is cheap: references are by id, with no FK. This also retires ADR-0041 d.1's prediction
that Brand/Model articles would one day need a port into Catalog.

**D2. Two aggregates.** ADR-0017's test: a part with outside references or an unbounded count is its own
root. A model is pointed at by articles, and Yamaha has 537 in the old data. So `GearBrand` and
`GearModel` are roots; `GearModel` holds a `GearBrandId`. `GearBrand::newModel()` is the factory
(`Attribute::newOption()`'s shape). An article's **subjects** give the opposite answer: nothing points at
them and there are at most 40, so they are a value of `Article`. Names are prefixed `Gear…` because
`ArticleKind::Brand` and `::Model` already exist in this context.

**D3. One match key, in PHP, in the Domain.** `MatchKey::of(string): ?MatchKey`:

1. `mb_convert_case($s, MB_CASE_LOWER_SIMPLE)`: 1:1, so the key fits the name's width (the
   `AttributeLabel::key()` lesson; `mb_strtolower` lengthens `İ`);
2. `preg_replace('/[^\p{L}\p{N}+#]+/u', '', …)`; `null` (invalid UTF-8) → no key;
3. no `\p{L}` or `\p{N}` left → no key. **No key never matches anything**, itself included.

Stored as `match_key varchar(100)` beside `name`, set with it by the aggregate, under plain unique indexes
(no expression index). The class docblock names Catalog's `AttributeLabel::key()` as a different fold.
**The key is persisted: changing the rule needs a backfill migration in the same PR**, hence AC-1's pinned
literals. Checked on the 5,217 used legacy models: 35 keys join more than one spelling, all of them the
same product; ignoring `+` would additionally join `microKORG XL` with `XL+`.

**D4. No SQL fold.** Neither `label_key` (lower-case only) nor `value_text` (raw) equals a match key, and
a second implementation in SQL would drift from the first. So names are always folded in PHP:

- *listing → articles*: the two labels are already on the page; fold them and look up two stored keys.
- *article → listings*: read the Brand option labels, fold them, keep the ids whose key is wanted; read
  the live listings with those options; fold each Model text; stop at six.

Rejected: a key column on `listing_attribute_value` (a stored match that needs a backfill, against the
owner's decision), and a SQL function like `search_fold()`.

**D5. Finding Brand and Model among a listing's details.** By attribute **code** and type in the effective
schema: `brand` + choice, `model` + text. C-21 makes a code unique along a branch. Constants
`DbalAttributeSchema::BRAND_CODE` and `MODEL_CODE`, in the read model of the context that owns codes.
`ListingController::details()` already loads the schema (with `code`), the values and the option labels,
so this costs nothing. `effectiveFor()` is active-only, so **archived** and **dormant** drop out by
themselves; a **stale** option is still labelled by `optionLabels()` and still matches.

This bends a written rule: `AttributeCode`'s docblock says codes are editable, so nothing may reference an
attribute by code. Nothing here **stores** a code: it is looked up on each read, a recode switches matching
off rather than corrupting data, and the unmatched page reports it (AC-8). ADR-0045 records the exception
and T12 updates the docblock. Rejected: a stored attribute id, which would be a setting per root category.

**Room for `listing-unlisted-brand`:** `articlesAbout()` and `modelNamesFor()` take the brand as a **name**, not
an option id, so a typed brand can use them unchanged. `liveWithBrand()` will need a second branch; do not
build it now.

**D6. Reads, each in the infrastructure of the table's owner** (ADR-0019 d.4). No Domain or Application
class needs another context's fact, so **there is no new port**. All crossings are UI reads of another
context's read model, the shape `ListingController` already uses. Search is not involved.

| Read model (owner) | New method | Used by |
|---|---|---|
| `Infrastructure/Editorial/…/DbalGear` (new) | `brands()`, `brand($id)`, `models($brandId)`: admin | gear admin |
| | `modelNamesFor(string $brandLabel): list<string>`: 1 statement; none when there is no key | `ListingFormBuilder` |
| | `articlesAbout(string $brandLabel, ?string $modelText)`: 1 statement, model articles or else brand articles, `status = 'published'`, limit 5 | `ListingController` |
| | `subjectsOf(Subjects)` (names and keys), `resolve(list of key pairs)`: 1 statement each | article admin, article page |
| `Infrastructure/Catalog/…/DbalAttributeSchema` | `gearAttributes()`: active `brand` choices with every option (id, label, archived, category) and active `model` texts; 1 statement | unmatched page, article page |
| `Infrastructure/Listing/…/DbalSellerDrafts` | `liveWithBrand(list $brandAttributes, list $options, list $modelAttributes)`: id, title, price, option id, Model text; newest first; 1 statement | article page |

- `articlesAbout()` uses `a.subjects->'models' @> to_jsonb(m.id::text)`. Never the jsonb `?` operator: PDO
  reads it as a placeholder. The "else" is decided in SQL (`about_model = (SELECT bool_or(about_model) …)`).
- `liveWithBrand()` filters on **attribute and option** ids, which is `idx_listing_attribute_value_option
  (attribute_id, option_id)`. It shares one private `LIVE` constant with `findPublished()`, so there is **no
  fifth copy** of L-30; `:now` is the `Clock`'s. It never names `seller_id`. Two Model rows for one listing
  (one dormant) are collapsed by id in PHP. An empty id list issues no statement.
- **Accepted:** it cannot see whether a Brand is dormant through a category move, because Listing may not
  read the tree. The listing is live and truly of that brand; only its details table hides it.
- `ponytail:` every live listing of the article's brands is read to show six (hundreds of short rows at the
  10,000-listing target). Upgrade: first select the distinct Model texts, fold them, then select six
  listings by exact text.
- `ponytail:` all Brand options are read on an article page with subjects (814 over the five roots; it was estimated as one root's 430 times the number
  of root categories). Cache the folded map if it shows up in a measurement.

**D7. Subjects on `Article`.** Value object `Subjects(list<GearBrandId>, list<GearModelId>)`: deduplicated,
≤ 20 each (the old data's maxima are 14 and 17), `none()`. One `jsonb` column `subjects`
(`{"brands":[…],"models":[…]}`) through `SubjectsType`, the `RoomListType` shape; the JSON keys are frozen.
`draft()` and `revise()` take it as a required last argument; E-10 is still checked before anything is
assigned. `DraftArticle`/`ReviseArticle` gain `brandIds` and `modelIds` **without defaults**: a revise
replaces, so a forgotten caller must fail. The handlers check existence through the gear repositories
(`UnknownGear`). No join table: nothing else writes subjects, and a few hundred articles need no index
(`ponytail:` a GIN index past some thousands). A dangling id is dropped by the joins and disappears at the
article's next save.

**D8. "About" is one textarea** (Q5): `Brand` or `Brand > Model` per line, split at the first `>` (no legacy
name contains one). Infrastructure folds the lines, resolves them in one statement and sends **ids**; the
Domain never parses this syntax. `trim: false`, no constraints, like its neighbours.

**D9. Suggestions: a `<datalist>` rendered by the existing morph.** Today **only the category select** asks
for a re-render: every other field is `norender|*` (`ListingForm::getDataModelValue()`). So the Brand
select gets the same `change->live#$render`, set in `ListingFormType`'s `attr`, **only when the schema has
both attributes**. No new JavaScript, no endpoint, no new Stimulus file, hence no Dockerfile or
`deploy.yml` line.

- `ListingFormBuilder::details()` rows gain `code`; a new `modelSuggestions($schema, $attributes)` finds the
  chosen option's plain label and asks `DbalGear::modelNamesFor()`. `SellController` calls it when it
  renders, `ListingForm::morph()` on a re-render. The names go to the template as a **non-LiveProp** public
  property, so 537 names are never client-held state.
- The builder stays the component's only door: `ListingFormIsolationTest` is unchanged and green.
- `list="listing-model-suggestions"` on the Model input; the control stays a `TextType`.
- Accepted: like a category change, a brand change after a 422 clears the shown errors, and a network
  failure during it wedges the component until a reload (ADR-0027's ceiling). `details_for` still equals
  the category then, so saving stays correct.

**D10. Uniqueness and concurrency.** G-3 and G-4: pre-check in the handler, index as the guarantee,
`GearNameTaken` from both (`DoctrineArticleRepository::save()`'s shape). A violation closes the EM, so every
admin action redirects (303) and every page reads through DBAL. No lock, no `version`: one admin, whole
valid saves (ADR-0041 d.8).

**D11 as built:** the generator (`mkgear.py`) and the CSV live with the other import files, outside the
repository, and the file is copied into the container for the import. The rest of D11 is the first draft.

**D11. The seed is a reviewed file, never a database link.** A one-off script, `scripts/legacy/gear-reference.py`,
runs on the owner's machine against the local legacy container and the brands CSV, and writes
`src/data/gear-reference.csv`. It is reviewed in the PR and ships in the image; `scripts/` is in
`.dockerignore`, so nothing in the image knows about MySQL. Production runs the import command.

- Script rules: CSV actions `import` and `merge` only, under their `label`; models used by an old offer or
  article; decode HTML entities; skip names without a key or over 100 characters; the most used spelling
  wins per key; the brands CSV starts with a UTF-8 BOM. It prints what it skipped, and names with `@` or a
  long digit run (9 of the used models) for a manual check, because members typed these names.
- The command clears the EntityManager after each brand: thousands of flushes over one growing identity
  map get slower with every row.

**D12. No events, no limiter, no public route.** Nothing would listen; public pages only gain reads.

## Domain (`Domain/Editorial`)

- `ValueObject/`: `MatchKey`, `GearName` (`MAX_LENGTH = 100`, `trim($s, ' ')`, `/\p{Cc}/u`, `key()`),
  `GearBrandId`, `GearModelId` (`UuidIdShape`, added to `UuidIdShapeTest`'s ring), `Subjects` (S3).
- `Entity/GearBrand`: `add(id, name)`, `newModel(id, name)`, `rename(name)`,
  `assertDeletable(bool $hasModels, bool $isSubject)`.
- `Entity/GearModel`: `@internal create()`, `rename(name)`, `assertDeletable(bool $isSubject)`.
- `Entity/Article`: `subjects` (S3).
- `Port/GearBrandRepository`, `Port/GearModelRepository`: `nextIdentity`, `find`, `findByKey` (for a model,
  within a brand), `save`, `remove`, `hasModels` (brand), `allExist(ids)` (S3). `ArticleRepository` gains
  `anyAboutBrand()` and `anyAboutModel()` (S3).
- `Exception/`: `InvalidGearName`, `InvalidGearBrandId`, `InvalidGearModelId`, `GearNameTaken`,
  `GearNotFound`, `GearNotDeletable`, `TooManySubjects`, `UnknownGear`.
- Events: none.

## Application (`Application/Editorial`)

- `AddGearBrand`, `RenameGearBrand`, `DeleteGearBrand`, `AddGearModel`, `RenameGearModel`,
  `DeleteGearModel`, each with a handler. The add handlers return the id.
- S1 ships the delete handlers with `isSubject` false; S3 replaces that with the port in the same commit
  that makes subjects storable.
- Queries: none; pages read `DbalGear`.

## Infrastructure

- **Tables (S1 migration):** `editorial_gear_brand (id uuid PK, name varchar(100), match_key varchar(100))`,
  `uniq_editorial_gear_brand_match_key (match_key)`; `editorial_gear_model (id uuid PK, brand_id uuid, name
  varchar(100), match_key varchar(100))`, `uniq_editorial_gear_model_brand_match_key (brand_id, match_key)`,
  which also serves reads by brand. No FK (ADR-0009). **S3 migration:** `editorial_article.subjects jsonb NOT
  NULL`, added with a default that is then dropped (`Version20261209194420`'s shape).
- XML mappings; DBAL types `editorial_gear_brand_id`, `editorial_gear_model_id`, `editorial_gear_name`,
  `editorial_match_key`, `editorial_subjects`.
- `Http/GearAdminController` under `/admin/gear` (`ROLE_ADMIN` twice, ADR-0005): `GET ''`, `GET /unmatched`,
  `GET /{id}`, and POSTs for add, rename and delete of a brand and of a model. Plain per-row forms and
  flashes, `AttributeAdminController`'s option actions. Templates in `templates/editorial/admin/gear/`, which
  `AdminLayoutTest` and `admin.css` already cover; a menu link in `admin/layout.html.twig`.
- `Console/ImportGearCommand` (S1). `Http/ListingsForArticle` (S3) composes D6's three reads for
  `ArticlesController::show()`.
- `listing/show.html.twig`: `aside.listing-articles` **after** `aside.listing-relay`, because `PublicListingTest`
  requires the relay aside right after the article. `editorial/show.html.twig`: `aside.article-listings`,
  outside `_article.html.twig`, which is also the admin preview.

## Interface boundary

| Input | Validated by |
|---|---|
| Gear name (form, CSV) | `GearName`; the form does not trim |
| Route ids | `Requirement::UUID` + the id value object; CSRF before the lookup |
| About lines | `MatchKey` + `resolve()`; unknown → 422; ids re-checked in the handler |
| CSV | exact header, valid UTF-8 per row by `GearName`; reported by line |
| Public pages | no new input |

## Tests touched on purpose

`PublicArticleTest` (budget: 1 without subjects, ≤ 4 with), `PublicListingTest` (≤ 6 for the values tree, which
has a `brand`), `ListingFormComponentTest` (a second re-render trigger when a `model` attribute exists; the
present fixture has none, so its cases stay), `EditorialIsolationTest` (two tables, one fold),
`ErasureCompletenessTest`, `UuidIdShapeTest`, `ArticleFactory` and every `Article::draft(`/`revise(` caller.

## ADRs and documents

- **ADR-0045 (new):** the gear reference in Editorial; two aggregates; matched by name on read under one
  PHP key; subjects as parts; suggestions by datalist.
- **Amendments:** 0017 (d.9/D14: Model is text with suggestions, so dependent options are no longer
  planned for it), 0019 (UI crossings Listing → Editorial, Editorial → Catalog and Listing), 0021 (listing
  page budget), 0027 (d.6: the Brand select also re-renders; new budgets), 0031 (`LIVE` is shared, no new
  copy), 0041 (d.1, article budgets, subjects). 0044 needs none.
- **Constitution §4:** Editorial's row gains the gear reference list and `GearBrand`, `GearModel`.
- **Roadmap:** item 5b's "a nullable link to a Catalog option is a later slice" is superseded; add this item.
  Note there that Model as text, and no Model facet, narrows PRD US-1 and its "Brand, Model" index line.

## Deployment

S1: migrate, deploy, `import-gear --dry-run`, then the import, then read `/admin/gear/unmatched`. S2: code
only. S3: **migrate before the code**, or every article page is a 500. Rolling S3's code back without its
migration breaks creating articles (`subjects` is NOT NULL with no default); run the down migration too,
which discards the subjects.

## Risks

1. **Silent emptiness.** Recoding `brand` or `model` switches everything off without an error. Guard: the
   unmatched page names a missing attribute.
2. **Name drift** between options and gear brands. Guard: the same page.
3. **Homoglyphs** (Cyrillic `С850`) never match. Accepted; the generator can list mixed-script names.
4. **Morph while typing.** Hand-check in a browser: choose a brand and type in Model immediately; the text
   and the focus must survive.

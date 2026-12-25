# Feature Spec: gear-reference

> The *what & why*. Disposable: it dies once the feature ships. Must not contradict the
> [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `gear-reference`: one curated list of brands and their models, used to connect
  articles and listings and to suggest models while selling. Three deployable slices (S1 list, S2
  suggestions, S3 article links); S2 and S3 each need only S1.
- **Bounded context(s):** **`Editorial`** owns the list (plan D1, Q1). **Listing** and **Catalog**
  gain read-model methods and form/controller changes only: no Domain or Application change in either.
- **Related PRD items:** US-1 (quick, accurate specifications). Owner decisions of 2026-12-23.
- **Governing ADRs:** [0017](../../adr/0017-attribute-schema-attributes-and-options-as-separate-aggregates.md),
  [0019](../../adr/0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md),
  [0021](../../adr/0021-listing-lifecycle-in-the-aggregate-completeness-on-public-writes-dispatch-after-commit.md),
  [0023](../../adr/0023-search-is-a-read-only-projection-over-catalog-and-listing-tables.md),
  [0027](../../adr/0027-symfony-ux-under-assetmapper-live-component-renders-controller-writes.md),
  [0031](../../adr/0031-listing-expiry-a-predicate-on-a-stored-instant-renew-rechecks-like-publish.md),
  [0041](../../adr/0041-editorial-context-one-article-with-a-kind-frozen-first-published-date-and-slug-markdown-in-infrastructure.md),
  and **ADR-0045** (new, task T0).
- **Status:** Q1–Q5 answered 2026-12-23. **S1 and S2 built and deployed 2026-12-25**; S3 built 2026-12-25
- **Date:** 2026-12-23

> **What this teaches.** (1) ADR-0017's part-or-aggregate test twice in one feature, with opposite
> answers: a model is its own aggregate, an article's links are parts. (2) A relationship can be
> **derived on read** instead of stored; the price is one exact, tested definition of "same name".
> (3) Repeating a concept in two contexts (Catalog's Brand *option*, Editorial's *gear brand*) is
> acceptable when each has its own job, provided the drift is made visible.

## Preconditions (met on dev and production, 2026-12-25)

- The 445 reviewed Brand options are in Catalog, on root category **Instruments**
  (`muzbar:catalog:import-brands`).
- The other four roots have their reviewed brands too (Sound 232, Lighting 62, Multimedia 39, DJ 36).
- **Every root** has an active **choice** attribute with code exactly **`brand`** and an active **text**
  attribute with code exactly **`model`**, both optional and inherited by every category below.

Without them (a new root, or a recode) S1 works fully; S2 and S3 show nothing on listings and forms, with no error (AC-10, AC-13).

## Ubiquitous language

| Term | Means | Not to be confused with |
|---|---|---|
| **Gear brand** (`GearBrand`) | A brand in the reference list. Exists once. | a **Brand option** (Catalog: a choice a seller picks, once per root category); a **Brand article** (an article kind) |
| **Gear model** (`GearModel`) | A model of exactly one gear brand. | the **Model detail** (a listing's free text); a **Model article** |
| **Match key** (`MatchKey`) | What is left of a name after ignoring case, spaces and punctuation; `+` and `#` stay. Two names are the same when their keys are equal. | Catalog's `label_key` (lower-case only); a slug |
| **Subjects** (`Subjects`) | The gear brands and models an article is about, chosen by the admin. | the article's kind |
| **Matched** | A listing's Brand and Model details, read now, have the keys of a gear brand and model. Never stored. | a link |
| **Unmatched option** | An active Brand option whose key belongs to no gear brand. | an archived option |

## User stories

As the **admin**, I want **one list of brands and models, and to say which of them an article is
about**, so that articles and listings about the same gear find each other. As a **seller**, I want
**model suggestions after I choose a brand**, without being limited to them. As a **reader or buyer**,
I want **to get from an article to gear for sale, and from a listing to articles about it**.

## In scope

- **S1.** The list; `/admin/gear` (add, rename, delete); a page of unmatched Brand options; an
  idempotent import command and the reviewed CSV it reads.
- **S2.** Model suggestions on `/sell` and the edit page.
- **S3.** "About" on the article form; articles on the listing page; live listings on the article page.

## Non-goals

- **No link stored on a listing**, no backfill, no event, no job, no cache.
- **No aliases** (*Strat* is not *Stratocaster*), no fuzzy match. **Model is not a search facet.**
- **No restriction** of what a seller types, and no "unknown model" warning.
- No importing of old articles, no change to article kinds, slugs or lifecycle, no public page per
  gear brand or model, no merging of brands, no moving a model to another brand.
- **Brands a seller typed because they are not listed** are a separate, deferred feature,
  [`listing-unlisted-brand`](../listing-unlisted-brand/feature-spec.md). Until it ships a listing without a
  Brand option matches nothing (AC-13); its AC-11 then extends the matching to the typed name.
- No sync between Brand options and gear brands: the unmatched page reports, a person decides.

## Invariants (series **G**, new)

| # | Rule | Kept by |
|---|---|---|
| **G-1** | A name is 1–100 characters after trimming spaces, no control characters, valid UTF-8, and its match key exists | `GearName` |
| **G-2** | The match key: Unicode composition (NFC), simple lower-casing, then keep only Unicode letters, numbers, `+` and `#`. A name with no letter or number has **no key** | `MatchKey`, the only definition |
| **G-3** | One gear brand per key | unique index (handler pre-check for a clean refusal) |
| **G-4** | One gear model per key **within its brand** | unique index (same) |
| **G-5** | A model's brand is fixed at birth | no method changes it |
| **G-6** | A brand that has models cannot be deleted | `GearBrand::assertDeletable()` on a fact |
| **G-7** | A brand or model that is a subject of any article (every status) cannot be deleted | the aggregate, on a fact |
| **G-8** | An article has at most 20 brand and 20 model subjects, without repeats, each existing when saved | `Subjects`; the article handlers |
| **G-9** | A listing matches a **brand** iff its Brand option's label has that brand's key; a **model** iff it matches the model's brand **and** its Model text has the model's key | the reads, by `MatchKey` |

G-6…G-8 have no lock: one admin, and a lost race leaves a model without a brand or a subject without a
row; both are dropped by every join.

## Acceptance criteria

### S1: the list

- [ ] **AC-1 (match key, G-2)** — same key: `SH-200`, `sh 200`, `SH200`, ` S.H./200 `; `Hughes & Kettner`
      and `hughes&kettner`; `Ямаха` and `ЯМАХА`. Different: `XL` and `XL+`, `B7` and `B7+`, `Höfner` and
      `Hofner`, Latin `C850` and Cyrillic `С850`, `Hughes & Kettner` and `Hughes and Kettner`. No key:
      `""`, `.`, `-`, `+`, `#`, invalid UTF-8. A 100-character name of `İ` has a key of ≤ 100 characters.
      **Pinned literals:** `microKORG XL+` → `microkorgxl+`; `Hughes & Kettner` → `hugheskettner`.
- [ ] **AC-2 (name, G-1)** — 1 and 100 characters accepted, 101 refused; `"  Roland "` stored `Roland`;
      `"Roland\0"` refused, not trimmed; `\n`, invalid UTF-8, `.` and `-` refused.
- [ ] **AC-3 (add, G-3, G-4)** — Ada adds `Roland`, then `SH-200` to it. Adding ` roland ` is refused,
      naming the existing `Roland`; so is `SH 200` under Roland. `SH-200` under **Korg** succeeds. A
      refused add issues no `INSERT`; a race lost at the index gives the same refusal, never a 500.
- [ ] **AC-4 (rename)** — `SH-200` → `SH 200` succeeds (same key, own row excluded) and keeps the id;
      a rename changes name and key together; a rename to another row's key is refused.
- [ ] **AC-5 (delete, G-6)** — a brand with a model is refused; without models it is deleted. A model is
      deleted. (Subjects: AC-17.)
- [ ] **AC-6 (admin wall)** — anonymous on every `/admin/gear…` route → `/login`; Bob (no role) → 403;
      a bad CSRF token → 403 before the lookup; an unknown id → 404. No GET writes.
- [ ] **AC-7 (admin pages)** — `/admin/gear` lists brands A–Z with model counts in **1** statement;
      `/admin/gear/{id}` shows one brand and its models A–Z in **≤ 2**. "Gear list" is in the admin menu.
- [ ] **AC-8 (unmatched options)** — `/admin/gear/unmatched` lists every **active** option of every active
      `brand` choice attribute whose key belongs to no gear brand, with its category. `Fender` (option)
      with gear brand `FENDER` is not listed, nor is `Hughes&Kettner` with `Hughes & Kettner`; renaming the gear brand to `Fender USA` lists it; an
      archived option is not listed. Every root category without its own
      active `brand` choice or `model` text attribute is named, with what it lacks. **≤ 2** statements.
- [ ] **AC-9 (import)** — `muzbar:editorial:import-gear <file>` reads a UTF-8 CSV with the
      columns `brand`, `model` and `action` (`import` or `drop`; blank model = the brand alone) and writes through the handlers. A second run creates nothing and
      changes nothing; a name already present under its key keeps its stored spelling. `--dry-run`
      writes nothing. A bad row is reported by line number and **nothing** is imported, exit code 1, like
      the brand and category imports (changed while building; the first draft imported the rest).

### S2: suggestions

- [ ] **AC-10 (suggestions)** — on `/sell` with Instruments' schema shown, choosing Brand `Roland` re-renders
      the form and the Model input's native `<datalist>` holds exactly Roland's models, A–Z. Korg replaces
      them; no brand, or an unmatched one, gives an empty list. With no `model` text attribute the Brand
      select asks for no re-render.
- [ ] **AC-11 (never restricts)** — `Totally Unknown 9000` as Model saves and publishes unchanged. The brand
      re-render keeps every typed value, the Model text included.
- [ ] **AC-12 (without JS, and budgets)** — the edit page and a 422 page already contain the datalist for the
      brand on the page. The live endpoint still writes nothing. One extra statement, only when both
      attributes are present and a brand is chosen: morph `/sell` ≤ **4**, edit ≤ **6**; otherwise the
      present ≤ 3 and ≤ 5.

### S3: articles and listings

- [ ] **AC-13 (listing page → articles)** — for a live listing with Brand `Fender` and Model `sh 200`: up to
      **5** published articles whose subjects include that model, newest first; **if there are none**, up to
      5 whose subjects include the brand itself. Drafts and unpublished articles never appear. No section
      at all when nothing matches, or when Brand is blank, archived as an attribute, or dormant. A Model
      without a Brand matches nothing. A **stale** Brand (archived option) still matches, as it is still shown.
- [ ] **AC-14 (late model)** — a listing saved **before** its model was added to the list shows the model's
      article as soon as both exist, with no write to any `listing_` table.
- [ ] **AC-15 (article page → listings)** — up to **6** live listings, newest first, matching any model subject;
      **if there are none**, those matching any brand subject. Draft, withdrawn, taken-down and expired
      listings never appear; a listing is live **at** its expiry second and gone one second later. Shown:
      title, price, link. A model subject alone does not make the article about its brand (Q4).
- [ ] **AC-16 (About field)** — both article forms have one optional field, one subject per line: `Roland` or
      `Roland > SH-200`, resolved by match key, pre-filled with the current names. An unknown line is a 422
      naming the **line number**, with the input kept and nothing written; repeated lines collapse; more
      than 20 of either is refused. Editable in every status; kind, slug freeze (E-10) and `published_at`
      are unaffected. Blank clears the subjects.
- [ ] **AC-17 (linked gear, G-7)** — deleting a brand or model that is a subject of a draft, published or
      unpublished article is refused. Renaming it keeps the link, and matching follows the **new** name.
- [ ] **AC-18 (privacy and budgets)** — no new statement names `seller_id`. Listing page: unchanged without
      a Brand value, **+1** with one (≤ **6**). Article page: **1** without subjects, ≤ **4** with. Article
      index: still 1. Admin article edit GET: ≤ **2**. A draft's or unknown article's 404 is unchanged.

### Cross-cutting

- [ ] **AC-19 (boundaries)** — Editorial's Domain and Application name no other context; the two new tables
      are named only under `Infrastructure/Editorial` and `migrations/`; Editorial names no other
      context's table. Exactly one file in `src/` defines the fold.
- [ ] **AC-20 (erasure)** — both new tables are in `ErasureCompletenessTest::HOLDS_NO_PERSON`; `editorial_article`
      stays there (it gains ids of gear only).
- [ ] **AC-21** — `make check` green, `make test` green twice in a row, `make migration.make` empty after
      each migration.

### AC-22: mutations that must bite

| | Mutation | Caught by |
|---|---|---|
| (a) | the key drops `+` | AC-1 |
| (b) | the key uses `mb_strtolower` | AC-1 (`ΗΧΟΣ`: final sigma; `İ` cannot tell, the key drops its dot) |
| (c) | an empty key counts as a key | AC-1, AC-2 |
| (d) | `GearName` uses PHP's default `trim()` | AC-2 |
| (e) | rename leaves the stored key | AC-4 |
| (f) | the pre-check forgets "except itself" | AC-4 |
| (g) | the unique violation escapes `save()` | AC-3 |
| (h) | model uniqueness ignores the brand | AC-3 |
| (i) | G-6 or G-7 dropped, or G-7 counts published articles only | AC-5, AC-17 |
| (j) | the unmatched page includes archived options, or compares `label_key` | AC-8 (`Hughes&Kettner` case) |
| (k) | the import renames an existing row, or writes on `--dry-run` | AC-9 |
| (l) | suggestions come from the stored brand, not the chosen one | AC-10 |
| (m) | the Model field becomes a select or refuses unknown text | AC-11 |
| (n) | the Brand select re-renders even without a `model` attribute | AC-10 |
| (o) | `status = 'published'` dropped from the articles read | AC-13 |
| (p) | brand articles are mixed in beside model articles | AC-13 |
| (q) | the model is matched without its brand | AC-13 (same model name under two brands) |
| (r) | the live predicate dropped, or `>` instead of `>=` | AC-15 |
| (s) | a model subject implies its brand | AC-15 |
| (t) | subjects assigned before E-10 is checked | AC-16 |
| (u) | an unknown line is silently dropped | AC-16 |

## Failure contract

| Condition | Expected behaviour |
|---|---|
| Bad gear name | 303 back, flash *"Enter a name of 1–100 characters, on one line, with at least one letter or digit."* |
| Name taken, by pre-check or race | 303, flash *"“Roland” is already in the list."* (the stored spelling) |
| Delete a brand with models | 303, flash *"Delete this brand's models first."* |
| Delete gear an article is about | 303, flash *"An article is about this. Edit the article first."* |
| Row gone (another tab) | 404 |
| Unknown line in About | 422 on `about`: *"Line 2: no such brand or model in the gear list."*; input kept |
| Too many subjects | 422 on `about`: *"An article can be about at most 20 brands and 20 models."* |
| Gear deleted between resolving and saving | the handler refuses with `UnknownGear`: 422 on `about`, *"Something here is no longer in the gear list. Check each line."* |
| Admin recodes or archives the `brand`/`model` attribute | sections and suggestions disappear, no error; the unmatched page says why (AC-8) |
| Brand option relabelled in Catalog | its listings stop matching at once; the option appears on the unmatched page |
| Listing whose Brand is **dormant** (category moved off the lineage) | not matched on its own page; may still appear on an article page (accepted, plan D6) |
| Two names meaning one thing | two rows; no aliases (accepted) |
| Two products with one key (`A-1`, `A1`) | one row, matched together (accepted; none of the used legacy models show it) |
| Code before migration | S1: `/admin/gear…` 500. S3: every article page and every listing page with a Brand 500. **Migrate first.** |

## Owner's answers (2026-12-23)

- **Q1.** `Editorial` owns the list.
- **Q2.** `+` and `#` count in a name (`microKORG XL` is not `microKORG XL+`), and so do accents. This narrows
  the earlier "ignoring punctuation".
- **Q3.** The first import holds the brands marked `import` or `merge` in the reviewed CSV and their models that
  an old offer or article used: 716 brands and 4,952 models over all five roots, 371 of the models marked
  for the owner's review. The rest can follow, as the command can be re-run.
- **Q4.** An article about a model is not about its brand unless the admin adds the brand.
- **Q5.** Subjects are entered in a text field, one name per line.

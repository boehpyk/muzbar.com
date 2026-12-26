---
paths:
  - "src/src/*/Search/**"
  - "src/src/Infrastructure/Shared/Benchmark/**"
  - "src/templates/search/**"
  - "src/assets/controllers/search_controller.js"
  - "src/tests/**/Search/**"
---

# Search and /browse

**Search is a read-only projection** ([ADR-0023](../../docs/adr/0023-search-is-a-read-only-projection-over-catalog-and-listing-tables.md)) —
established by `search-browse`:

- **`Infrastructure/Search/` may read any context's tables and writes none** — the one exception to
  ADR-0019 d.4. `SearchIsolationTest` fails on a write keyword, `seller_id`, or a select-star there
  (`SELECT l.*` reads `seller_id` without naming it — mutation (l) survived until that scan existed);
  `ListingIsolationTest`'s table scans admit that directory and no other. No Search table, no
  migration: a Search-owned table is a new ADR.
- **Watch item — the coupling breaks at runtime, not compile time.** A column rename or meaning change
  in `listing_listing`, `listing_attribute_value`, `catalog_category`, `catalog_attribute` or
  `catalog_attribute_option`, and **every new "not public" predicate** (`listing-expiry`'s), must grep
  `Infrastructure/Search/` and go into `PostgresSearch`'s **one matching fragment** — S-1/S-2/S-6 have
  exactly one definition there. `BrowseListingsTest` (the lifted fixture) is what fails.
- **No lock, no transaction on reads** (D6) — each statement reads its own snapshot; a stale count for
  one page view is accepted. Never wrap a Search read in `holdSteady()`.
- **Never use `InputBag`'s typed getters on public query strings.** `$request->query->all('f')` throws
  `BadRequestException` (400) when `f` is a string; `get()`/`getInt()` throw on arrays. `BrowseController`
  reads `$request->query->all()` once and normalises shapes; the Domain decides meaning. Mutation (m).
- **A malformed or non-string `category` is the same 404 as an unknown one** — handed to the handler
  as `''` so one `catch` builds every 404, and no Search statement runs. A route `requirements` regex
  cannot help: it does not apply to query parameters.
- **S-23: the cover is `l.photos->0` in `HIT_COLUMNS`** — display only. Never in `matching()`, never a join or a second
  statement, and a malformed one throws. `hit()` shares the columns; alert mails ignore the cover.
- **The `EXPLAIN` test must `ANALYZE` its tables inside DAMA.** With seq scans off, the pkey and
  `idx_listing_attribute_value_option` tie on a dozen rows; once autovacuum has seen earlier tests'
  rolled-back rows the planner flips to a full pkey scan and the test fails on every run, while a
  fresh test DB passes. `SearchIndexUsageTest` pins its statistics; the deleted phase1-gate copy was
  green by luck.
- **S-12 — never clamp a range to `NumberRules` on a read** (no rules clause, no HTML `min`/`max` on
  the range inputs). Bounds bite on writes only (ADR-0021); a read clamp would hide stored values the
  moment an admin narrows them. Mutation (m).
- **Number stats ride the count statement — never `GROUP BY value_int`** (that yields one row per
  value, not per attribute; mutation t). The filter keeps `v.value_int IS NOT NULL` beside the option
  and boolean arms (mutation n).
- **No casts on bounds.** `value_int` and `price_amount` are `bigint`; pdo_pgsql sends
  `ParameterType::INTEGER` untyped, so the column decides. A `::int` breaks above 2^31 (mutation i).
- **Blank = absent, not zero.** A JS-free form submits every empty `r[…][min|max]`; `FilterRequest`
  drops `''` (mutation q). Never `all('r')`/`all('price')` — the `InputBag` footgun again (mutation p).
- **Price is one currency, and lives in the one fragment** — `$omit` never skips it, so it filters every
  count (mutation s). Bounds without a valid currency are dropped whole (ADR-0024).
- **Two `Currency` enums: add a currency to both.** Search's `Domain/Search/ValueObject/Currency`
  mirrors Listing's; `CurrencyMirrorTest` pins cases **and** `minorUnits()` (an exponent drift is a
  ×100 bug). The allow-list is `USD`/`EUR`/`SEK`. **Removing a code is a data question**: a stored row
  naming it no longer hydrates (500 on `/browse` too) — run a pre-deploy row check, like `UAH`'s.
- **The text index is a trigger, and the trigger names `title` and `description`** (ADR-0025). A
  rename or type change of either column must redefine `search_listing_text_sync()` **in the same
  migration** — otherwise every listing write fails at runtime, not at the rename. Doctrine will not
  help: the table, both functions and the trigger are invisible to `schema:validate` and
  `migration.make`; `SearchTextSchemaTest` (AC-6) is their only shape guard.
- **Never `to_tsquery`, `plainto_tsquery` or `unaccent` in `Infrastructure/Search`** — only
  `search_tsquery()` and `search_fold()` (a `SearchIsolationTest` scan). `unaccent` maps letters
  (`ʼ`, `ː`) to tsquery syntax *after* any PHP sanitizer has run, so `to_tsquery` on anything
  user-derived is a 500. **PHP never folds or lower-cases** — that would be a second mangling.
- **Never `SET pg_trgm.*` per request** — it leaks into every later statement on that request's connection. Tuning is `ALTER
  DATABASE … SET`, `search-benchmark`'s call.
- **Rebuild = `UPDATE listing_listing SET title = title`** (the backfill is the write path). Run it
  after a PostgreSQL major upgrade or any change to the fold or configuration.
- **A raw `UPDATE` of `description` alone must refresh the text** — the trigger is `UPDATE OF title,
  description`; handler tests cannot tell (every revise lists `title`), so `SearchTextSyncTest` does
  it with raw SQL (mutation m).
- **The text EXPLAINs need `enable_indexscan = off`** on top of seq scans off: on a fresh
  `muzbar_test` the planner picks a full `search_listing_text_pkey` scan for both legs. That proves
  usability only; choice on real volume is `search-benchmark`'s.

**The search page's enhancement** ([ADR-0028](../../docs/adr/0028-search-page-enhanced-by-re-requesting-itself-the-url-is-the-state.md)):

- **The page is the component.** Never a fragment endpoint, a `Sec-Fetch-*`/`X-Requested-With`
  branch, or a Live Component for `/browse` without its own ADR — each is a second rendering path
  and, here, a second place to keep the `browse` limiter. `BrowseUiTest` (AC-1) and the scans
  (AC-2) bite.
- **The status line lives outside `<main>`** (inside the `data-controller="search"` wrapper). Inside,
  it is replaced on every swap and screen readers stop announcing — nothing else notices.
- **Control ids are built from meaning** (`search-q`, `search-f-<attr>-<value>`,
  `search-r-<attr>-min|max`, `search-price-*`). Focus restoration depends on them; a `loop.index`
  id silently moves focus to the wrong checkbox (mutation (e)).
- **No `input` listener on `/browse`, ever** — no search as you type (the box is CPU-bound,
  ADR-0026). The text box searches on submit only; the scan fails on `input->` or `'input'`.
- **`data-search-url` is built from the surviving query** (`searchParams` in Twig), never the raw
  query string — the controller pushes it.
- **The compiled `controllers/search_controller-*.js` has its own Dockerfile `ls` and `deploy.yml`
  fetch** — app controllers follow ADR-0027's rule too. A new controller adds both.

**Search near** ([ADR-0040](../../docs/adr/0040-search-near-a-snapped-centre-and-a-fixed-radius-haversine-in-the-one-fragment.md)):

- **Three snaps must agree** — `Location` (write), `Near` (read; `NearMirrorTest`) and
  `search_controller.js`'s `snapped()` (`SearchUiScanTest`). Change the grid in all three in one PR.
- **The JS snap is the only guard between a GPS fix and the address bar.** Every coordinate write is
  `this.snapped(position.coords.…)`; no `toFixed(6)`, no `watchPosition`, no storage (the scan).
- **Never `acos`/`asin` in the near clause** — float noise past 1 is SQLSTATE 2201F (a 500). Compare
  haversines; the bound is computed in PHP. Never a longitude `BETWEEN` (breaks at the antimeridian).
- **`near` takes no default** in `FilterRequest::parse()`, `AlertCriteria::fromQuery()`,
  `BrowseListings` and `SubscribeToSearch` — a forgotten caller must fail, not match broader.
- **`near` is last in `toQuery()` and absent when absent** — emitting `near: []` or moving it changes
  every stored `criteria_key` (duplicate alerts). `pausedReason()`'s `match` has no default: a new
  `droppedFrom()` kind needs its arm, or `/alerts` 500s.
- **A new filter-carrying link on `/browse` uses `carried`** (one Twig variable); "Clear filters"
  carries nothing. `BrowseNearPageTest` scans every `href`.
- **`option[selected]` on `/browse` now includes the radius select** (25 by default) — scope selectors
  to the control you mean (`#search-price-currency`).
- **Benchmark locations come from `crc32b`, never `mt_rand`** — drawing from the stream would change
  B1–B9 for a seed.

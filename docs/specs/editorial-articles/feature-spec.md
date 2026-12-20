# Feature Spec: editorial-articles

> The *what & why*. Disposable: it dies once the feature ships and its behaviour lives in tests +
> code. Make it **executable** (measurable, enumerated), not pretty. Must not contradict the
> [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `editorial-articles`, Phase 3 item **5b** — the `Editorial` context's first slice
  (added by the owner 2026-12-20; not in the PRD; depends on nothing)
- **Bounded context(s):** **`Editorial`** — **a new context** (Constitution §4 amendment): one
  aggregate, `Article`, one table `editorial_article`. **Identity:** nothing (the existing
  `ROLE_ADMIN` wall, ADR-0005). **No Catalog, Listing, Directory, Search or Notification change**
  beyond one nav link in the shared public layout.
- **Related PRD items:** none — owner decision recorded in the roadmap (§Phase 3, *Editorial*,
  grilling Q1–Q30 of 2026-12-20, **settled; not reopened here**). Serves PRD §1's acquisition goal
  (indexable content before Billing launches).
- **Governing ADRs:** [ADR-0005](../../adr/0005-auth-oauth2-google-plus-api-keys.md) (admin =
  `ROLE_ADMIN`, two locks), [ADR-0006](../../adr/0006-dual-styling-admin-public.md) (admin layout;
  **amended**: the admin-template scan covers `editorial/admin/`),
  [ADR-0007](../../adr/0007-persistence-conventions-for-domain-aggregates.md) (XML, DBAL types,
  UUIDv7, whole seconds), [ADR-0008](../../adr/0008-domain-events-recorded-on-the-aggregate.md) (no
  event — plan D8), [ADR-0016](../../adr/0016-category-tree-per-node-aggregates-under-one-tree-lock.md)
  (the slugger and the "unique violation closes the EM → re-render through DBAL" rule),
  [ADR-0021](../../adr/0021-listing-lifecycle-in-the-aggregate-completeness-on-public-writes-dispatch-after-commit.md)
  / [ADR-0036](../../adr/0036-directory-context-service-provider-copied-lifecycle-geopoint-two-doubles-tick-guarded-by-version.md)
  (the lifecycle **copied a third time**, with `published_at` frozen — **cross-reference amendment
  to ADR-0036**), [ADR-0038](../../adr/0038-directory-map-osm-raster-tiles-through-an-nginx-cache-places-is-the-component.md)
  (one-statement index with `COUNT(*) OVER ()`), and **ADR-0041** (new, task T0).
- **Status:** Draft — awaiting owner approval
- **Date:** 2026-12-20

> **What this slice teaches, beyond the feature.**
>
> 1. **A context can be content, not commerce.** `Editorial` shares no fact with any other context:
>    no owner, no category, no listing. It imports nothing; `EditorialIsolationTest` proves it.
> 2. **The same lifecycle a third time, and a third difference.** `Listing` gates publish and moves
>    `published_at`; `ServiceProvider` has no gate and moves it; `Article` has no gate and **never
>    moves it** (E-9) — because here `published_at` is a public fact (the date on a news item and
>    the order of an index), not "when did this go live again". Copy the shape, write down the
>    difference, no base class.
> 3. **An identifier that becomes public freezes.** A slug is a draft's working name until the first
>    publish, then a URL someone may have linked to. The aggregate holds the rule (E-10) on the one
>    fact that can never be undone — *was it ever published* — not on the current status.
> 4. **Not every rule is the Domain's.** "No raw HTML, no unsafe link, no image in the rendered
>    body" is a property of **presentation**: nothing inside calls a renderer, so there is no port,
>    and the rule lives in Infrastructure (`ArticleMarkdown`) with its own tests (plan D6). The
>    Domain stores Markdown source and judges only what makes the source well-formed.

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Article** | One editorial page: kind, title, slug, lede, text, status, first-published date. The aggregate `Article`. Written by an admin. | a listing (gear for sale); a place |
| **Kind** | Exactly one of **News**, **General**, **Brand**, **Model** — fixed when the article is created. Code: `ArticleKind`. UI labels: *News*, *Article*, *Brand*, *Model*. | a category (Catalog's tree); a Catalog **Brand/Model option** — a Brand article is free-standing and references no option |
| **Section** | The URL word for a kind: `news`, `articles`, `brands`, `models` (`/news/{slug}`, index `/news`). Infrastructure only. | the kind itself (General ↔ `articles`) |
| **Title** | One line, 1–150 characters. The page's `<h1>`, `<title>`, `og:title`. | the slug |
| **Lede** | One paragraph, one line, 1–300 characters, shown under the title and used as `<meta name="description">` / `og:description`. | the text's first paragraph |
| **Text** | The body as **Markdown source**, non-empty, no length cap. Stored as written; rendered on every view. | the **rendered body** (HTML, never stored) |
| **Slug** | `^[a-z0-9]+(-[a-z0-9]+)*$`, ≤ 100, unique **within its kind**. Derived from the title when left blank. Editable until the first publish, then **frozen**. | a Catalog slug (another context's rule, copied not shared) |
| **Draft / Published / Unpublished** | The article's status. Only **published** articles are public. Nothing returns to draft. Only a draft may be deleted. | Directory's *withdrawn*, Listing's *withdrawn* (same shape, other words, other owners) |
| **First published** (`published_at`) | The instant of the first publish. Never moves — republishing keeps it. Shown as the date on News/General. | "last updated" (not tracked) |
| **Preview** | The rendered article on the admin edit page, from the **last saved** version, through the public page's partial. | a public preview URL (does not exist) |

## User story

As the **admin** (`ROLE_ADMIN`), I want **to write news items, general articles and brand/model
pages in Markdown, keep them as drafts while I check the preview, publish, edit and unpublish them**
so that **muzbar has indexable content before launch**.

As a **visitor** (anonymous or signed in) or a **crawler**, I want **to read a published article at
a stable, readable URL, and browse each section's index** — with a description and canonical URL a
search engine can use.

## In scope

- **`/admin/articles`** — a table of every article (title, kind, status, first-published date,
  links), newest first, filterable by `?kind=` and `?status=` (bad values dropped).
- **`/admin/articles/new`** — kind (radio), title, slug (optional — derived when blank), lede, text;
  **Save draft** only (Q1).
- **`/admin/articles/{id}/edit`** — title, slug (read-only once ever published), lede, text; kind
  shown, not editable; **Save** and, unless published, **Save and publish**; **Unpublish** (when
  published) and **Delete** (when a draft) as their own CSRF-protected POSTs; the **preview** of the
  saved version under the form.
- **Public:** `/news`, `/articles`, `/brands`, `/models` (indexes, 20 per page) and
  `/{section}/{slug}` (the article). Indexable: canonical link, meta description, `og:title`,
  `og:description`; Umami on.
- **Markdown** via `league/commonmark` (new Composer dependency) — CommonMark core, raw HTML
  stripped, unsafe links dropped, images rendered as their alt text, external links `rel="noopener"`.
- **One "News" link** in the public nav.
- **`EditorialIsolationTest`**; `AdminLayoutTest` widened to `templates/editorial/admin/`.

## Non-goals (explicit, hold the line)

- **No images, uploads or file storage** (its own slice); `![…](…)` renders as its alt text.
- **No author, byline or author column** — nothing to erase (ADR-0009's list unchanged).
- **No scheduling, no backdating** — `published_at` is the first publish's `Clock` now.
- **No domain event**, no listener, no mail (plan D8).
- **No `version`, no optimistic lock** — one admin; last write wins (owner).
- **No rate limiter, no HTTP cache** on public pages.
- **No redirect table** — a slug never changes after first publish, so none is needed.
- **No link to Catalog options** for Brand/Model articles (Model options do not exist; a nullable
  link is a later slice).
- **Not in `/browse`, full-text search or alerts**; **no sitemap.xml, no RSS** (`ponytail:` sitemap).
- **No public preview** — draft/unpublished is the same 404 for admins too.
- **No nav links for Articles/Brands/Models** yet; `/` stays the coming-soon stub.
- **English only**; no translations of articles.
- **No Markdown syntax extensions** (tables, strikethrough, footnotes, heading permalinks, GFM
  autolinks). `ExternalLinkExtension` is used **only** for the `rel` attribute (plan D6).
- **No admin styling** (ADR-0006's deferred `admin-styles`); the preview is unstyled on the admin
  layout.

## Acceptance criteria (the Definition of Done checklist)

Fixture: **Ada**, a verified member with `ROLE_ADMIN` (granted before sign-in); **Bob**, a verified
member without it. A **valid input**: kind `news`, title `Fender opens a Gothenburg store`, slug
blank, lede `The first Fender-run shop in Scandinavia opens on Saturday.`, text
`"## Opening day\n\nDoors open at **10:00**. See [the map](https://www.openstreetmap.org/).\n"`.

### Value objects (Domain unit, no kernel)

- [x] **AC-1 (`ArticleTitle`, E-2)** — accepts 1 and 150 characters (`mb_strlen`; 150 Cyrillic
      letters accepted, 151 refused), `"  Title "` stored `Title` (`trim($raw, ' ')`); refuses blank,
      `"   "`, any `\p{Cc}` (`\t`, `\n`, `\0` — `"Title\0"` **refused, not trimmed**), invalid UTF-8
      (`"T\xC3"`). Fixed messages, no input echoed.
- [x] **AC-2 (`ArticleLede`, E-3)** — the same rules at 1–300; a lede with `\n` or `\r` is refused
      (one line — it is the meta description).
- [x] **AC-3 (`ArticleText`, E-4)** — accepts a 1-character text and a 200 000-character text (no
      cap); `\t`, `\n`, `\r` kept; leading/trailing `" \t\n\r"` trimmed; refuses `""`, `" \n\t "`,
      `"# Hi\0"`, `"\x07"`, invalid UTF-8. The stored value is the Markdown **source**, byte-equal to
      the trimmed input (`<script>` inside it is accepted here — rendering is AC-22's job).
- [x] **AC-4 (`ArticleSlug`, E-5)** — accepts `a`, `fender-stratocaster`, `2026-winter-namm`, a
      100-character slug, ` Fender-Strat ` (stored `fender-strat`); refuses `""`, `-a`, `a-`,
      `a--b`, `a_b`, `å`, `a b`, `a/b`, 101 characters, `"abc\0"` (**refused, not trimmed**),
      `"abc\n"`. `MAX_LENGTH = 100` is the column width.
- [x] **AC-5 (kind, status)** — `ArticleKind` has exactly `News = 'news'`, `General = 'general'`,
      `Brand = 'brand'`, `Model = 'model'` with `label()` *News*, *Article*, *Brand*, *Model*;
      `ArticleStatus` exactly `Draft`, `Published`, `Unpublished`. An unknown kind string →
      `InvalidArticleKind` in the handler.

### Aggregate (Domain unit)

- [x] **AC-6 (draft, E-7)** — `Article::draft(id, kind, title, slug, lede, text)` yields a `Draft`
      with those values and `publishedAt() === null`. There is no other constructor and no setter
      for kind (E-1).
- [x] **AC-7 (lifecycle, E-8)** — `publish($t1)` on a draft → `Published`; again → no-op;
      `unpublish()` → `Unpublished`; again → no-op; `publish($t2)` → `Published`. `unpublish()` on a
      draft throws `ArticleNotPublished` and changes nothing. No method returns an article to
      `Draft`.
- [x] **AC-8 (first published never moves, E-9)** — after the sequence in AC-7, `publishedAt()` is
      **`$t1`**, never `$t2`; it is set by the first `publish()` and by nothing else.
- [x] **AC-9 (revise)** — `revise(title, slug, lede, text)` replaces all four at once in every
      status; it never changes kind, status or `publishedAt`.
- [x] **AC-10 (slug frozen, E-10)** — on a published article and on an **unpublished** one,
      `revise()` with a different slug throws `ArticleSlugFrozen` **before anything is assigned**
      (title, lede, text unchanged); with the same slug it succeeds. On a draft any valid slug is
      accepted.
- [x] **AC-11 (delete guard, E-11)** — `assertDeletable()` passes on a draft and throws
      `ArticleNotDeletable` on a published and on an unpublished article.

### Application / Feature (real DB, DAMA)

- [x] **AC-12 (create)** — Ada `POST /admin/articles/new` with the valid input → 303 to
      `/admin/articles/{id}/edit`, flash *"Article saved as a draft."*; one `editorial_article` row:
      `kind = 'news'`, `slug = 'fender-opens-a-gothenburg-store'` (derived by
      `AsciiSlugger('en', [])`), `status = 'draft'`, `published_at` NULL, `text` byte-equal to the
      input minus the trailing `\n`, `id` a UUIDv7. A title `Bass & Guitars` with a blank slug
      derives `bass-guitars` (never `bass-and-guitars`). A typed slug `Fender-Store` is stored
      `fender-store`. A title deriving no slug (`"!!!"`) with a blank slug → 422 on `slug`, *"Enter a
      slug: one could not be derived from this title."*, nothing written.
- [x] **AC-13 (refusals re-render)** — each refusal in the failure contract → **422**, the form
      re-rendered with Ada's input intact and the error on the named field; no row written or
      changed. Every text field reaches its VO **untrimmed by the form** (`trim: false`):
      `"Title\0"` is refused with the title message.
- [x] **AC-14 (slug taken, E-6 — refused, never suffixed)** — with a **news** article `store`
      present, creating another news article with slug `store` → 422 on `slug`: *"“store” is
      already used by another news article."*; **no `INSERT` is issued** (the pre-check answered —
      `QueryRecordingStatement`); still one row. Creating a **brand** article with slug `store`
      succeeds (unique per kind). Revising a draft's slug to a taken one → the same 422.
- [x] **AC-15 (slug race — the index is the backstop)** — with the repository's pre-check made to
      answer "free" while a conflicting row is inserted first (a `RacingArticleRepository` fixture,
      raw DBAL on the same connection): the create → the **same** 422 as AC-14 (re-rendered without
      the closed EntityManager — through `DbalArticles`), never a 500; the edit → likewise.
- [x] **AC-16 (publish, edit live, unpublish, republish)** — Ada edits a draft with **Save and
      publish** → 303 to the edit page, flash *"Article published."*, `status = 'published'`,
      `published_at` = the `Clock`'s now (one flush). Editing the published article's title with
      **Save** changes the public page on the next GET. `POST …/unpublish` → 303, flash *"Article
      unpublished."*, public page 404. **Save and publish** again → public, **`published_at`
      unchanged**.
- [x] **AC-17 (slug read-only after first publish)** — the edit page of a published and of an
      unpublished article renders the slug **disabled** with the help *"The address is fixed once an
      article has been published."*; a POST carrying another `slug` leaves the stored slug unchanged
      (the disabled field keeps the model value; the Domain's own refusal is AC-10). A draft's slug
      field is editable and a change is saved.
- [x] **AC-18 (kind fixed)** — the edit form has no kind field; a POST carrying
      `article_form[kind]=brand` for a news article is ignored (`allow_extra_fields`), kind stays
      `news`. `ReviseArticle` has no kind.
- [x] **AC-19 (delete — drafts only)** — `POST /admin/articles/{id}/delete` on a draft → 303 to
      `/admin/articles`, flash *"Article deleted."*, row gone. On a published or unpublished article
      → 303 to its edit page, flash *"Only drafts can be deleted. Unpublish it instead."*, row
      unchanged. The Delete button renders only on drafts; Unpublish only on published articles.
- [x] **AC-20 (admin wall)** — anonymous `GET`/`POST` on every `/admin/articles…` route →
      `/login` (entry point); Bob → **403**; nothing written. Unknown or malformed `{id}` → 404.
      Unpublish/delete with a bad CSRF token → **403 before the lookup**, nothing changed.
- [x] **AC-21 (admin table and budgets)** — `/admin/articles` lists every article, newest first
      (`id DESC`), with kind label, status and first-published date; `?kind=brand` and
      `?status=draft` filter, combinable; `?kind=x`/`?status[]=y` are dropped (200, unfiltered).
      Statement budgets (user refresh excluded): admin index **1**, edit GET **1** (the preview is
      rendered from that row), new GET **0**. No admin GET issues `INSERT`/`UPDATE`/`DELETE`.

### Rendering (Infrastructure, `ArticleMarkdown`)

- [x] **AC-22 (Markdown safety, E-13)** — rendering each input gives:
      - `<script>alert(1)</script>` (an HTML block) → output contains neither `<script` nor
        `&lt;script` nor `alert(1)` (**stripped**, not escaped);
      - `Hi <b onclick="x()">there</b>` → `<p>Hi there</p>` (inline HTML stripped, text kept);
      - `<img src=x onerror=alert(1)>` and `<iframe src="https://evil.example">` → no `<img`, no
        `<iframe`, no `onerror`;
      - `[x](javascript:alert(1))`, `[x](JaVaScRiPt:alert(1))`, `[x](vbscript:x)`, `[x](data:text/html,x)`,
        `<javascript:alert(1)>` → no `javascript:`, `vbscript:` or `data:` in any `href`
        (case-insensitive);
      - `![a cat](https://example.com/cat.png)` → `a cat`, **no `<img`**;
      - `[OSM](https://www.openstreetmap.org/)` → `<a href="https://www.openstreetmap.org/" rel="noopener">`
        — `rel` exactly `noopener` (no `nofollow`, no `target`); `[browse](/browse)` and
        `https://muzbar.com/…` links carry no `rel`;
      - `## Opening day` → `<h2>`; `**b**` → `<strong>`; a fenced code block with `<b>` inside →
        `&lt;b&gt;` in `<pre><code>`.
- [x] **AC-23 (one escape hatch)** — under `templates/editorial/` nothing uses `|raw` or
      `autoescape false`; the article body is output only through the `article_markdown` filter
      (the one `is_safe: ['html']`); title and lede are autoescaped (`<b>Title</b>` as a title shows
      `&lt;b&gt;`). A scan test.

### Public pages

- [x] **AC-24 (article page)** — anonymous `GET /news/fender-opens-a-gothenburg-store` of the
      published fixture → 200; `<h1>` = title; the lede in `p.article-lede`; the date
      `<time datetime="2026-…">` (News and General only — a Brand/Model page has no date); the
      rendered body; `<title>` = *"{title} — muzbar"*; `<meta name="description" content="{lede}">`;
      `<meta property="og:title" content="{title}">`; `<meta property="og:description"
      content="{lede}">`; `<link rel="canonical" href="https://…/news/fender-opens-a-gothenburg-store">`
      (absolute, from the route); **no** `noindex`; the Umami snippet present when configured.
      A lede containing `"` is attribute-escaped.
- [x] **AC-25 (one 404, E-12)** — a draft, an unpublished, an unknown, a wrong-kind
      (`/brands/<a news slug>`), an upper-case (`/news/Fender-Opens…`) and a malformed slug
      (`/news/a--b`, `/news/a_b`, a 101-char slug) → **one identical 404** (normalised like
      `ReadsListingPages`) for anonymous, for Bob **and for Ada**; a malformed or upper-case slug
      issues **no** statement. The slug route has no `requirements` on `{slug}`.
- [x] **AC-26 (article budget)** — the article page is **exactly 1** statement (user refresh
      excluded); it filters `status = 'published'`, `kind` and `slug` in SQL.
- [x] **AC-27 (indexes)** — `/news` lists published News only, **newest first by `published_at`**
      (ties by `id DESC`), each with title link, lede and date; `/articles` likewise for General;
      `/brands` and `/models` **A–Z by `lower(title)`** without dates. Drafts, unpublished and other
      kinds never appear. 20 per page; `?page=2` shows 21–40 with "Newer"/"Older" (or "Previous"/
      "Next") links; a bad `page` (`0`, `x`, `page[]=1`, `51`) is dropped to page 1 (200); a
      well-formed page past the end → 404. An empty section → 200 *"Nothing here yet."* Canonical:
      the bare path on page 1, `?page=n` otherwise; a fixed meta description per section.
- [x] **AC-28 (index budget)** — each index is **exactly 1** statement (`COUNT(*) OVER ()` for the
      total — no second count query).
- [x] **AC-29 (public GETs write nothing)** — no public article or index GET issues
      `INSERT`/`UPDATE`/`DELETE`.
- [x] **AC-30 (nav)** — the public layout has exactly one `a[href="/news"]` with text *News*, for
      anonymous and signed-in visitors; no nav link to `/articles`, `/brands`, `/models`. The admin
      layout's pages render it too (layout inherited) — harmless. Existing nav tests stay green.

### Cross-cutting

- [x] **AC-31 (context isolation)** — `EditorialIsolationTest`: nothing under `Domain/Editorial` or
      `Application/Editorial` references another context (only `Editorial\` and `Shared\`);
      `editorial_` table names appear only under `Infrastructure/Editorial` and `migrations/`;
      `Infrastructure/Editorial` names no `identity_`, `listing_`, `catalog_`, `directory_`,
      `notification_`, `search_` table; every scan asserts it read > 0 files. `AdminLayoutTest` scans
      `templates/editorial/admin/` too (every file extends `admin/layout.html.twig`).
- [x] **AC-32 (silence)** — every refusal above is a 4xx and logs nothing at `error` — except the
      framework's own `request.ERROR` line for the bad-CSRF 403 and Bob's 403 (directory-provider-
      profile AC-27's precedent); `RecordingSentryTransport` receives nothing a test did not expect.
- [x] **AC-33 (tests bite)** — each mutation fails a named test (recorded in the commit message):
      - (a) `publish()` moves `publishedAt` on republish → AC-8 / AC-16
      - (b) `unpublish()` allowed on a draft → AC-7
      - (c) E-10 dropped from `revise()` → AC-10
      - (d) E-10 keyed on `status === Published` instead of "ever published" → AC-10 (unpublished case)
      - (e) E-10 checked **after** assigning title/lede/text → AC-10
      - (f) `assertDeletable()` passes an unpublished article → AC-11 / AC-19
      - (g) `findPublished()` without `status = 'published'` → AC-25
      - (h) `findPublished()` without the `kind` predicate → AC-25 (wrong-kind case)
      - (i) the public slug normalised (lower-cased/trimmed) before lookup → AC-25 (upper-case case)
      - (j) `html_input: 'escape'` (or `'allow'`) instead of `'strip'` → AC-22
      - (k) `allow_unsafe_links: true` → AC-22
      - (l) the image renderer removed (core `<img>` renderer used) → AC-22
      - (m) `ExternalLinkExtension` with `nofollow: 'external'` or `open_in_new_window: true` → AC-22
      - (n) `|raw` on the lede, or the filter applied to the title → AC-23
      - (o) the handler's slug pre-check removed → AC-14 (an `INSERT` is issued)
      - (p) `save()` lets `UniqueConstraintViolationException` escape → AC-15
      - (q) the 422 re-render reads through the EntityManager → AC-15 (500 on a closed EM)
      - (r) a second statement on the article page or the index (e.g. a separate `COUNT(*)`) →
        AC-26 / AC-28
      - (s) `/brands` ordered by date, or `/news` by title → AC-27
      - (t) `ArticleSlug` with PHP's default `trim()` → AC-4 (`"abc\0"` laundered)
      - (u) `ArticleText` checking emptiness before trimming → AC-3 (`" \n\t "` accepted)
      - (v) a `Domain/Editorial` file imports `App\Domain\Catalog\ValueObject\CategorySlug` → AC-31
      - (w) `#[IsGranted('ROLE_ADMIN')]` **and** the `access_control` line removed → AC-20
      - (x) unpublish's CSRF check moved after the lookup → AC-20 (unknown id + bad token is a 404,
        not a 403)
      - (y) the edit form maps `kind` (revise changes kind) → AC-18
      - (z) the canonical link or the meta description dropped, or `noindex` added → AC-24
      - (aa) the derived slug from the framework `slugger` service (`&` → `and`) → AC-12
        (`Bass & Guitars`)
- [x] **AC-34** — `make check` green, `make test` passes **twice in a row**, Deptrac 0 violations
      with `--fail-on-uncovered`, `make migration.make` empty after T9, CI-mode run
      (`php -d zend.assertions=-1 vendor/bin/phpunit`) green; `composer.lock` gains
      `league/commonmark` ^2 and its dependencies only.

---

## Failure contract

| Condition | Expected behaviour | Kind |
|---|---|---|
| Title blank / > 150 / control chars / invalid UTF-8 | `InvalidArticleTitle` → 422 on `title`: *"Enter a title of 1–150 characters, on one line."* | user error |
| Lede blank / > 300 / line break / control chars | `InvalidArticleLede` → 422 on `lede`: *"Enter a lede of 1–300 characters, as one paragraph without line breaks."* | user error |
| Text blank / control chars / invalid UTF-8 | `InvalidArticleText` → 422 on `text`: *"Write the article text."* / *"The text contains characters that aren't allowed."* | user error |
| Slug malformed / > 100 | `InvalidArticleSlug` → 422 on `slug`: *"Use lower-case letters, digits and single hyphens (max 100)."* | user error |
| Slug blank and underivable | 422 on `slug`: *"Enter a slug: one could not be derived from this title."*; no command sent | user error |
| Slug taken within the kind | `ArticleSlugTaken` → 422 on `slug`: *"“{slug}” is already used by another {kind} article."* with the lower-case kind word (*news*, *brand*, *model*); for General just *"…by another article."* (never *"another Article article"*) — worded once, by `ArticleSlugTaken::in()` (amended at `/verify`: the code won — the pre-check and the race must say the same thing); never suffixed | user error |
| Slug taken — lost race at the index | Same 422; the EM is closed, so the page re-renders from `DbalArticles` + the submitted form | race |
| Slug changed after first publish (tampered POST past the disabled field) | The disabled field ignores it; a direct handler call → `ArticleSlugFrozen` → 422 on `slug`: *"The address is fixed once an article has been published."* | tampering |
| Unknown kind (tampered radio) | `ChoiceType` refuses → 422 on `kind`: *"Choose news, article, brand or model."* | tampering |
| Unpublish a draft | `ArticleNotPublished` → 303 edit page, flash *"This article is not published."* | user error |
| Unpublish an unpublished article | No-op → 303, flash *"Article unpublished."* | idempotent |
| Delete a published/unpublished article | `ArticleNotDeletable` → 303 edit page, flash *"Only drafts can be deleted. Unpublish it instead."* | user error |
| Article deleted in another tab, then saved/unpublished here | `ArticleNotFound` → 404 | race |
| Two tabs edit one article | Last write wins (no `version`, owner decision); every invariant still holds — each save is a whole, valid state. A tab publishing while another deletes: the delete reads the row first; if it loaded a draft and the publish commits between, the delete removes a just-published article (one admin, `ponytail:`) | accepted |
| Bad CSRF on the form | 422, the form's CSRF error | tampering |
| Bad CSRF on unpublish/delete | 403 before the lookup | tampering |
| Anonymous on `/admin/articles…` | Entry point → `/login` | authz |
| Signed-in non-admin | 403 (`ROLE_ADMIN` — ADR-0005's two locks) | authz |
| Draft / unpublished / unknown / wrong-kind / malformed / upper-case slug on a public URL | One 404, for everyone including admins | by design |
| Index `page` malformed or > 50 | Dropped to page 1, 200 | by design |
| Index `page` well-formed but past the last article | 404 (no indexable empty pages) | by design |
| A text so long the POST exceeds `post_max_size` | PHP drops the body; the form fails its CSRF check → 422 with the CSRF error. Accepted (no cap by decision) | limit |
| Markdown the renderer cannot parse | CommonMark has no parse errors — every input renders something | n/a |
| Deploy window: code before migration | `/admin/articles…` and the four sections 500 until `migrate`; nothing else affected. Migrate first. | deploy |
| Postgres down | The usual 500 | dependency |

---

## Open questions for the owner

The 2026-12-20 grilling settled every requirement; these are the only gaps the plan found. Each has
a default the plan is written to.

- **Q1 — May an article be published straight from the create form?** The grilling put the preview
  on the edit page. **Default: no** — create has only *Save draft* and redirects to the edit page,
  so nothing goes public before its preview has been seen. *Save and publish* lives on the edit
  page. (Directory and `/sell` offer it on create; this differs on purpose, because their pages
  have no preview to read first.)

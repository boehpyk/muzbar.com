# ADR-0041: Editorial context — one `Article` with a kind, a copied lifecycle whose first-published date never moves, slugs unique per kind and frozen at first publish, Markdown rendered in Infrastructure

- **Status:** Accepted
- **Date:** 2026-12-20
- **Established by** the `editorial-articles` slice ([spec](../specs/editorial-articles/feature-spec.md)
  Q1; [plan](../specs/editorial-articles/technical-plan.md) D1–D11; requirements settled by the owner's
  grilling of 2026-12-20; owner approved 2026-12-20 with Q1 at its default — create saves a draft
  only) — Phase 3 item 5b.
- **Amends** ADR-0036 (the lifecycle's third copy, with `published_at` frozen) and ADR-0006 (the
  admin-template scan covers `templates/editorial/admin/`) — see the dated 2026-12-20 amendments at
  the foot of each. **Constitution §4** gains the `Editorial` row.
- **Applied, not amended:** ADR-0005 (the admin wall: `ROLE_ADMIN`, two locks), ADR-0007
  (persistence conventions), ADR-0009 (the erasure list — unchanged: no personal data), ADR-0016
  (the slugger rule and "a unique violation closes the EM → re-render through DBAL").

## Context

The owner wants indexable content before Billing launches: news items, general articles and pages
about brands and models, written by the admin in Markdown, kept as drafts until previewed, then
published, edited, unpublished. Forces:

- **No existing context owns editorial content.** Catalog owns the schema (a Brand *option* is a
  label, not a page), Listing owns ads, Directory owns places. Filing articles in any of them would
  make that context's language lie.
- **Nothing here needs another context's fact**: no owner (admin-only, no author column), no
  category, no option reference.
- **The lifecycle exists twice already** (`Listing`, `ServiceProvider`), copied, not shared
  (ADR-0036 d.3) — and both move `published_at` on publish-again.
- **A published URL is a promise**: it may be linked and indexed. A redirect table is a feature of
  its own.
- **Markdown becomes HTML in someone's browser.** What HTML may reach it is a security rule, and
  nothing inside the hexagon renders an article — only Twig does.
- **One admin, one box.** No concurrency worth a lock; public pages must be cheap (ADR-0026's box is
  CPU-bound on `/browse`).

## Decision

1. **`Editorial` is a new bounded context with one aggregate, `Article`, and no cross-context port
   (D1).** `Domain/Editorial` and `Application/Editorial` import only themselves and
   `App\Domain\Shared`; `EditorialIsolationTest` proves it. Constitution §4 gains *`Editorial` |
   editorial content — news, general articles, brand and model pages | `Article`*. A later
   Brand/Model ↔ option link would be Editorial's **own** port into Catalog, its adapter in
   `Infrastructure/Catalog/Integration` (ADR-0019 d.4) — nothing is scaffolded now.
2. **One aggregate with a `kind`, not four aggregates (D2).** News, General, Brand and Model share
   every field, every rule and the lifecycle: one concept filed in four sections. `kind` is fixed at
   birth (E-1) — it is half of the public URL and half of the uniqueness key. `ArticleKind::label()`
   holds the UI words (*News*, *Article*, *Brand*, *Model*); the URL word (`news|articles|brands|
   models`) is routing and lives in Infrastructure (`ArticleSection`).
3. **The lifecycle is `Listing`'s shape, copied a third time (D3)** — `Draft → Published ⇄
   Unpublished` (E-8), own `ArticleStatus`, **no base class, trait or shared enum**. Two named
   differences, so nobody "aligns" them:
   1. **No gate** — every field is required at birth and on every revise (E-7), so `publish()`
      checks nothing (ServiceProvider's reason).
   2. **`publishedAt` is set by the first publish and never again (E-9).** Here it is a **public
      fact** — the date printed on a news item and the order of `/news` — so republishing after a
      typo fix must not bump an old story to the top. No backdating, no scheduling: it is the
      `Clock`'s now at the first publish.
   The word is **Unpublished**, not *Withdrawn*: an article is not withdrawn from a market.
4. **The slug: a VO for the shape, a pre-check plus a unique index for uniqueness, the aggregate for
   the freeze (D4).**
   - *Shape (E-5):* `ArticleSlug` **copies** `CategorySlug`'s grammar (never imports it, ADR-0019
     d.2), with `MAX_LENGTH = 100`, `trim($value, ' ')` (never PHP's default list, which launders
     `"abc\0"`) and `/D` on the regex.
   - *Derivation:* Infrastructure only — `ArticleSlugDeriver`, a copy of `CategorySlugDeriver` with
     its **own** `AsciiSlugger('en', [])` (the framework `slugger` maps `&` to `and`). Used only
     when the submitted slug is blank.
   - *Uniqueness (E-6):* `UNIQUE (kind, slug)` across **every status**. No lock: the **index is the
     guarantee**; `ArticleRepository::isSlugTaken()` is the handler's pre-check, so the common case
     is a clean 422 with the EntityManager still open. `save()` maps the unique violation to
     `ArticleSlugTaken`; the EM is then closed, so every admin page re-renders from `DbalArticles`.
     **Refused, never suffixed.**
   - *Freeze (E-10):* `revise()` refuses a different slug once `publishedAt !== null`, **before any
     assignment** — keyed on "ever published", not on the current status, because an unpublished
     article's URL may already be linked and it may come back. The URL never changes, so no
     redirect table.
5. **Hard delete for drafts only, guarded by the aggregate (D5, E-11).** ADR-0012 says an aggregate
   does not govern its own non-existence — unless deletion has a rule that can be wrong. Here it has
   one (only a draft, never public, may vanish; a published URL is unpublished, never 404'd by a
   delete), so `Article::assertDeletable()` holds it and the handler calls `remove()`. One row,
   through the EM. The publish-in-one-tab / delete-in-another race is accepted with a `ponytail:`.
6. **Markdown is rendered in Infrastructure, on read, by `league/commonmark`; no Domain port (D6).**
   The Domain stores the **source** (`ArticleText`) and judges only well-formedness. "What HTML may
   reach a browser" is a presentation rule, **E-13**, owned and tested in Infrastructure:
   `ArticleMarkdown`, a Twig extension with one filter, `article_markdown` (`is_safe: ['html']`),
   over one converter — `CommonMarkCoreExtension` only (no GFM); `html_input: 'strip'`,
   `allow_unsafe_links: false`; images rendered as their alt text by a renderer registered above
   core's; `ExternalLinkExtension` with `internal_hosts: ['muzbar.com']`, `noopener: 'external'`,
   `nofollow: ''`, `noreferrer: ''`, `open_in_new_window: false`. The grilling's "no extensions" is
   read as **"no syntax extensions"**: `ExternalLinkExtension` adds no syntax, only `rel` on
   off-site links. The filter is the only `is_safe` output under `templates/editorial/`; a scan
   forbids `|raw` and `autoescape false` there. Rendered on every view; a `ponytail:` names the
   cache to add if a profile ever shows it.
7. **Public reads: one statement each, in SQL, never the aggregate (D7).** The article page filters
   `kind`, `slug` and `status = 'published'` in SQL; a malformed **or non-canonical** slug is a 404
   with no statement. Indexes use `COUNT(*) OVER ()` (ADR-0038's shape), 20 per page, News/General
   by `published_at DESC, id DESC`, Brand/Model by `lower(title), id`; past the end → 404. **One 404**
   for draft, unpublished, unknown, wrong-kind and malformed — admins included (E-12). No index for
   the section lists (`ponytail:`).
8. **No domain event, no limiter, no `version`, no lock (D8).** No consumer exists for an
   `ArticlePublished` (ADR-0008: add it with its first listener). One admin: last write wins; every
   save is a whole valid state, so no invariant can be split by interleaving (contrast Directory's
   D-13). Editorial reads no Catalog fact, so no `holdSteady()`.
9. **Admin UI: Catalog admin's conventions, one controller, JS-free (D9)** — `/admin/articles`
   under ADR-0005's two locks; create has **Save draft** only (Q1); the edit page has Save, Save and
   publish, and CSRF-first Unpublish/Delete POSTs; the preview is the **stored** version through the
   public page's partial, so what is previewed and what is public are one template. Templates extend
   `admin/layout.html.twig`.
10. **SEO in the page, not a framework (D10)** — meta description, `og:title`, `og:description` and
    an absolute canonical link in `base.html.twig`'s `head` block; no `noindex`; Umami on.
11. **Nav: one "News" link (D11)**, after "Places". The other sections get links when they have
    content.

## Alternatives

- **Four aggregates (`NewsItem`, `GeneralArticle`, `BrandPage`, `ModelPage`)** — ADR-0036's "same
  shape is not a base class" taken past its reason: these are not four concepts with four owners.
- **Articles inside Catalog (Brand/Model) or Listing** — those contexts' language would lie, and
  News/General would have nowhere to go.
- **A shared lifecycle base class or trait with `Listing`/`ServiceProvider`** — three lifecycles now
  differ on two axes (gate, `published_at`); any shared guess is wrong for one of them.
- **Suffixing a taken slug (`-2`)** — publishes a URL nobody chose.
- **A redirect table for changed slugs** — a feature, an admin UI and a lookup on every 404, to
  serve a change nobody needs once the slug freezes at first publish.
- **Freezing the slug on `status === Published`** — an unpublished article's URL is still linked and
  indexed, and it can be republished.
- **A `MarkdownPort` in the Domain** — a port with no inside caller (Constitution §4.3, ADR-0038's
  `MapPort` reasoning).
- **Storing rendered HTML** — a second copy of the body to keep in step, and a stored copy of
  whatever the renderer's configuration was on the day it was written.
- **`html_input: 'escape'`** — a pasted `<script>` would be printed as text on the public page;
  `strip` makes it vanish in the preview, where the admin sees it.
- **A Markdown Twig bundle (`twig/markdown-extra`)** — its default converter configuration is not
  ours, and one more bundle buys nothing over a ~30-line extension.
- **Backdating or scheduling `published_at`** — out of scope (grilling); the first publish's `Clock`
  now is the only source.

## Consequences

- A fourth public section family (`/news`, `/articles`, `/brands`, `/models`) and a new Composer
  dependency, `league/commonmark` ^2 (plus `league/config`, `dflydev/dot-access-data`,
  `nette/schema`, `nette/utils`) — granted to Infrastructure only by Deptrac's `Vendor` catch-all.
- **The lifecycle now has three copies and three differences.** A fourth context needing it copies
  again and writes down its own difference.
- **E-13 is the security-critical rule of this slice and lives outside the Domain.** Changing the
  converter's configuration, adding an extension or upgrading `league/commonmark` re-runs
  `ArticleMarkdownTest`; adding a second `is_safe` filter or `|raw` under `templates/editorial/`
  fails a scan.
- **A slug is forever once published.** Fixing a typo in a published URL means a new article.
- **`editorial_article` holds no personal data** — not on ADR-0009's erasure list.
- Migrate before or with the code; until then `/admin/articles…` and the four sections are 500s and
  nothing else is affected.

### Amendment, 2026-12-25 — Editorial also owns the gear list ([ADR-0045](./0045-gear-reference-a-curated-brand-and-model-list-in-editorial-matched-by-name-on-read.md))

Decision 1 expected Brand and Model articles to need a port into Catalog one day. They will not: articles
link to Editorial's own `GearBrand` and `GearModel` (their subjects, replaced by every revise and never frozen).
Budgets become: article page one statement without subjects, at most four with; admin edit page at most two.

### Amendment, 2026-12-25 — an article may have a header image ([ADR-0046](./0046-images-files-in-a-volume-behind-a-port-per-context-processed-by-gd-in-the-request.md))

`Article` gains one optional `HeaderImage` with required alt text (E-14…E-16), set and removed by their own
commands in any status; it never changes status, slug or `published_at`. Pictures **in the text** are still
rendered as their alt text. Statement budgets are unchanged: the image is a column of the row already read.

### Amendment, 2026-12-26 — our own pictures render in the text ([spec](../specs/article-body-images/feature-spec.md); ADR-0046, amendment of the same day)

1. **Decision 6, and the amendment above: one kind of image now renders.** The only `<img>` a text can produce (E-13)
   is a body picture of ours: a parsed URL of exactly `/media/article-body/{32 hex}-large.webp` whose file exists.
   `src`, `width` and `height` are written by us, never copied from the text. Every other image is still its alt text,
   and `article_markdown` is still the only `is_safe` filter.
2. **Decision 9 ("JS-free"): the new and edit pages have one enhancement**, which inserts the snippet at the cursor.
   Without JavaScript the upload's answer opens in a new tab with the snippet to copy.

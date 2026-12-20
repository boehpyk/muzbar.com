# Technical Plan: editorial-articles

> The *how*. Disposable. Written after the feature-spec is drafted, approved with it before any code.
> Follows DDD canonical order. Decisions are numbered **D1…** so ADR-0041 can cite them.

## Decisions

**D1 — `Editorial` is a new bounded context with one aggregate, `Article`, and no cross-context
port.** No existing context owns editorial content: Catalog owns the schema (a Brand *option* is a
label, not a page), Listing owns ads, Directory owns places. Putting articles in any of them would
make that context's language lie. Nothing in this slice needs another context's fact — there is no
owner (admin-only, no author column), no category, no option reference. So `Domain/Editorial` and
`Application/Editorial` import only themselves and `App\Domain\Shared` (`Clock`, `UuidIdShape`);
`EditorialIsolationTest` (copied from `DirectoryIsolationTest`) proves it. **Constitution §4
amendment:** a row `Editorial | editorial content — news, general articles, brand and model pages |
Article`. The later Brand/Model ↔ option link (roadmap) would be Editorial's *own* port into Catalog,
adapter in `Infrastructure/Catalog/Integration` (ADR-0019 d.4) — nothing to scaffold now.

**D2 — One aggregate with a `kind` enum, not four aggregates.** News, General, Brand and Model share
every field, every rule and the lifecycle (grilling). Four classes would be ADR-0036's "same shape is
not a base class" taken past its reason: these are not four concepts with four owners, they are one
concept filed in four sections. `kind` is fixed at birth (E-1) because it is half of the public URL
and half of the uniqueness key (E-6): changing it would move the URL, which E-10 forbids once
published, and before publishing the admin can delete and recreate. `ArticleKind::label()` holds the
UI words (ProviderKind's precedent); the **URL word** (`news|articles|brands|models`) is routing and
lives in Infrastructure (`ArticleSection`).

**D3 — The lifecycle is `Listing`'s shape, copied a third time; publish has no gate; `published_at`
never moves.** `Draft → Published ⇄ Unpublished` (E-8): `publish()` no-op when published,
`unpublish()` refused on a draft and no-op when unpublished, nothing returns to `Draft`. Own
`ArticleStatus` enum — **no base class, trait or shared enum** with `Listing`/`ServiceProvider`.
Two differences, each named in the docblock so nobody "aligns" them:
1. *No gate* — every field is required at birth and on every revise (E-7), so nothing can be
   missing at publish (ServiceProvider's reason, ADR-0036 D3).
2. *`publishedAt` is set by the first publish and never again* (E-9). In Listing and Directory it
   moves on publish-again; here it is a **public fact** — the date printed on a news item and the
   order of `/news` — and republishing after a typo fix must not bump an old story to the top. No
   backdating, no scheduling: it is the `Clock`'s now at the first publish.
The word is **Unpublished**, not *Withdrawn*: the grilling chose it, and an article is not withdrawn
from a market.

**D4 — The slug: a VO for the shape, a handler pre-check + unique index for uniqueness, the
aggregate for the freeze.**
- *Shape (E-5)* — `ArticleSlug`, `CategorySlug`'s grammar **copied** (contexts never import each
  other's VOs, ADR-0019 d.2) with two deliberate differences: `MAX_LENGTH = 100`, and
  `trim($value, ' ')` — **never PHP's default list**, which launders `"abc\0"` (CLAUDE.md, ADR-0029
  footgun). Lower-cases (`strtolower`) like its twin. The docblock names the twin.
- *Derivation* — Infrastructure, never the Domain (CategorySlug's rule): `ArticleSlugDeriver`, a
  copy of `CategorySlugDeriver` truncating at `ArticleSlug::MAX_LENGTH`, with its **own** inline
  `AsciiSlugger('en', [])` in `services.yaml` (not the framework `slugger`, which maps `&` to `and`
  and follows the request locale). Used only when the submitted slug is blank. Copy rather than
  share: the two derivers bind two contexts' max lengths; a shared one would be a cross-context
  Infrastructure import for five lines.
- *Uniqueness (E-6)* — `UNIQUE (kind, slug)` across **every status** (a draft holds its slug; an
  unpublished article's URL is still reserved — it can come back). Not decidable by one aggregate and
  there is no lock: the **index is the guarantee**; `ArticleRepository::isSlugTaken(kind, slug,
  except)` is the handler's pre-check, so the common case is a clean 422 with the EntityManager still
  open (ADR-0016's Catalog C-3 shape). `save()` maps the unique violation to `ArticleSlugTaken`
  (`DoctrineCategoryRepository::save()`'s shape); the EM is then closed, so **every admin page
  re-renders from `DbalArticles`**, never through the EM. **Refused, never suffixed** (grilling): a
  silent `-2` would publish a URL nobody chose.
- *Freeze (E-10)* — `revise()` refuses a different slug when `publishedAt !== null`, **before any
  assignment**. Keyed on "ever published", not on the current status: an unpublished article's URL
  may already be linked and indexed, and it may be republished. No redirect table is needed because
  the URL never changes. The edit form renders the slug `disabled` once `publishedAt` is set, so the
  ordinary path never reaches the refusal (the Domain test is its proof — the `ChoiceType` footgun's
  shape: HTTP cannot see a Domain that accepts it).

**D5 — Hard delete for drafts only (E-11), guarded by the aggregate.** ADR-0012: an aggregate does
not govern its own non-existence — but here deletion **has** a rule that can be wrong (only a draft,
which was never public, may vanish; a published URL must be unpublished, never 404'd by deletion).
Put the part that can be wrong in the Domain: `Article::assertDeletable()` throws
`ArticleNotDeletable` unless `Draft`; the handler then calls `ArticleRepository::remove()`. Not a
bulk or set-based delete — one row, through the EM. The publish-in-tab-A / delete-in-tab-B race is
accepted (one admin, no `version` — owner) with a `ponytail:` at the call site naming the upgrade
(`DELETE … WHERE id = :id AND status = 'draft'`, rowCount check).

**D6 — Markdown is rendered in Infrastructure, on read, by `league/commonmark`; no Domain port.**
Nothing inside the hexagon renders an article — only Twig does — so a `MarkdownPort` would be a port
with no inside caller (Constitution §4.3's `MapPort` reasoning, ADR-0038). The Domain stores the
**source** (`ArticleText`) and judges only well-formedness (non-empty, no control chars, valid UTF-8);
"what HTML may reach a browser" is a presentation rule, **E-13**, owned and tested in Infrastructure.
- `Infrastructure/Editorial/Presentation/ArticleMarkdown` — a Twig extension (`AbstractExtension`)
  exposing one filter, `article_markdown`, `is_safe: ['html']`, over one `MarkdownConverter` built in
  its constructor:
  - `Environment` with `CommonMarkCoreExtension` only (no GFM: no tables, autolinks, strikethrough);
  - config `html_input: 'strip'`, `allow_unsafe_links: false` (grilling) — `strip`, not `escape`:
    an admin pasting a `<script>` sees it vanish in the preview rather than printed as text;
  - **images disabled** by registering, at a priority above core's, a renderer for
    `League\CommonMark\Extension\CommonMark\Node\Inline\Image` that renders only its children (the
    alt text, escaped by the child renderers). No `<img>` can be produced; there is no file storage
    to point one at (grilling);
  - `ExternalLinkExtension` with `internal_hosts: ['muzbar.com']`, `noopener: 'external'`,
    `nofollow: ''`, `noreferrer: ''`, `open_in_new_window: false`. It adds **no syntax** — it only
    sets `rel` on links whose host is not ours, which is exactly the grilling's "external links
    `rel="noopener"`, no `nofollow`". The grilling's "no extensions" is read as "no syntax
    extensions"; ADR-0041 records the reading. `muzbar.com` is a literal, not `DEFAULT_URI`: articles
    are written for production, and in dev an absolute link to muzbar.com is just as internal.
- Rendered **on every view** (no HTTP cache, no stored HTML — grilling). The converter is linear in
  the input; the text is admin-written. `ponytail:` in the extension — cache the rendered HTML keyed
  by `(id, md5(text))` if a profile ever shows the render on a hot path.
- The filter is the **only** `is_safe` output under `templates/editorial/`; a scan forbids `|raw`
  and `autoescape false` there (AC-23).

**D7 — Public reads: one statement each, in SQL, never the aggregate.**
- *Article page* — `DbalArticles::findPublished(ArticleKind, ArticleSlug)`:
  `SELECT kind, slug, title, lede, text, published_at FROM editorial_article WHERE kind = :kind AND
  slug = :slug AND status = 'published'` — served by the unique index. The controller parses the URL
  slug with `ArticleSlug::fromString()` and requires `toString() === $raw`, so a malformed **or
  non-canonical** (upper-case, padded) slug is a 404 with **no statement** — one URL per article,
  and the canonical link agrees with the address bar.
- *Index* — `DbalArticles::published(ArticleKind, int $page)`: `SELECT slug, title, lede,
  published_at, COUNT(*) OVER () AS total … WHERE kind = :kind AND status = 'published' ORDER BY
  <order> LIMIT 20 OFFSET :offset` (`/places`' shape, ADR-0038). Order by kind, in the read model:
  News/General `published_at DESC, id DESC`; Brand/Model `lower(title), id`. `PER_PAGE = 20`,
  `MAX_PAGE = 50` (`DbalPlaces`' constants, copied). A well-formed page past the end returns no rows
  → **404** (page > 1 only), so no empty page is indexable; page 1 empty → 200 *"Nothing here yet."*
- **One 404** for draft, unpublished, unknown, wrong-kind, malformed (E-12) — for admins too; the
  admin preview is the edit page (grilling). No route `requirements` on `{slug}`.
- **No index for the section lists.** A few hundred rows at most; a seq scan over `editorial_article`
  is cheaper than a plan. `ponytail:` in `DbalArticles` — `(kind, status, published_at DESC)` when a
  section passes ~1 000 published rows.

**D8 — No domain event, no limiter, no `version`, no lock.** No consumer exists for an
`ArticlePublished` (no sitemap, no RSS, no search — all out); add it with its first listener
(ADR-0008). No rate limiter on public pages (grilling; one cheap statement each, unlike `/browse`'s
planner-bound page — ADR-0026). One admin: last write wins (owner); every save is a whole valid
state, so no invariant can be split by interleaving (contrast Directory's D-13, where a rule spans
two columns another tab may write). No `holdSteady()`/tree lock: Editorial reads no Catalog fact.

**D9 — Admin UI: Catalog admin's conventions, one controller, JS-free.** `/admin/articles` under
the existing two locks (`access_control ^/admin(/|$)` already matches; `#[IsGranted('ROLE_ADMIN')]`
on the controller). Admin `{id}` routes use `requirements: ['id' => Requirement::UUID]` like
`CategoryAdminController` (an admin 404 has no parity to keep). Every admin page reads through
`DbalArticles` (the closed-EM rule, D4). Create has **Save draft** only (Q1 default); the edit page
has Save, Save and publish (unless published), and separate POSTs for Unpublish and Delete with CSRF
checked **first** (403). The preview under the form is the **stored** version rendered through the
public page's partial, `editorial/_article.html.twig` — so "what you preview" and "what is public"
are one template. Templates extend `admin/layout.html.twig` (no public CSS, no Umami).

**D10 — SEO in the page, not a framework.** `base.html.twig`'s existing `head` block carries the
meta description, `og:title`, `og:description` and `<link rel="canonical">` (absolute,
`url('app_article', …)` — correct behind Traefik because `TRUSTED_PROXIES` is set on the box). No
`noindex` (unlike `/browse`). `<title>` = *"{title} — muzbar"*. Umami stays on (base layout). Index
pages: canonical = bare path on page 1, `?page=n` otherwise; a fixed description per section.

**D11 — Nav: one "News" link**, after "Places", for everyone (grilling). The other sections get links
when they have content.

## Domain layer (pure PHP) — `App\Domain\Editorial`

- **Aggregate `Entity/Article`** (`final class`, plain `private` properties — ADR-0007): `id`,
  `kind`, `title`, `slug`, `lede`, `text`, `status` (default `Draft`), `publishedAt` (`?`).
  - `static draft(ArticleId, ArticleKind, ArticleTitle, ArticleSlug, ArticleLede, ArticleText): self`
  - `revise(ArticleTitle, ArticleSlug, ArticleLede, ArticleText): void` — E-10 → assign all four.
  - `publish(\DateTimeImmutable $now): void` — no-op if published; `publishedAt ??= $now`; status.
  - `unpublish(): void` — draft → `ArticleNotPublished`; no-op if unpublished; status.
  - `assertDeletable(): void` — not draft → `ArticleNotDeletable`.
  - Readers for every field; `wasEverPublished(): bool` (`publishedAt !== null`) for the form.
  - Docblock: the E-series, D3's two differences, "no events" (D8), "no owner — admin-only, no
    author column, nothing to erase".
- **Invariants (new `E-` series):**
  - **E-1** — kind ∈ {News, General, Brand, Model}, fixed at birth; no method changes it.
  - **E-2** — title: 1–150 characters (`mb_strlen`) after `trim($raw, ' ')`; no `\p{Cc}`; valid UTF-8.
  - **E-3** — lede: 1–300 characters after `trim($raw, ' ')`; no `\p{Cc}` (one line); valid UTF-8.
  - **E-4** — text: Markdown source, non-empty after `trim($raw, " \t\n\r")`; of `\p{Cc}` only
    `\t\n\r`; valid UTF-8; **no length cap**.
  - **E-5** — slug: `^[a-z0-9]+(-[a-z0-9]+)*$` after `strtolower(trim($raw, ' '))`, 1–100.
  - **E-6** — `(kind, slug)` is unique across every article, every status. Kept by the unique
    index; the handler's pre-check is a courtesy that keeps the EM open (D4).
  - **E-7** — every field is required at birth and on every revise, so a draft is always complete
    and `publish()` checks nothing.
  - **E-8** — lifecycle `Draft → Published ⇄ Unpublished`; nothing returns to `Draft`; `unpublish()`
    on a draft refused; repeats are no-ops.
  - **E-9** — `publishedAt` is null exactly until the first publish, then fixed forever.
  - **E-10** — once ever published, the slug never changes; checked before any assignment.
  - **E-11** — only a draft may be deleted.
  - **E-12** — an article is public iff `Published`; kept by the two public reads, in SQL.
  - **E-13** — *(Infrastructure, D6)* the rendered body contains no raw HTML from the source, no
    link with an unsafe scheme, no image; external links carry `rel="noopener"` and nothing else.
- **Value objects** (`final readonly`): `ArticleId` (`use UuidIdShape;` + `malformed()` →
  `InvalidArticleId`; joins `UuidIdShapeTest`'s ring), `ArticleKind` (enum + `label()`),
  `ArticleStatus` (enum), `ArticleTitle`, `ArticleLede`, `ArticleText`, `ArticleSlug` —
  `fromString()`, `toString()`, `equals()`, `MAX_LENGTH` constants (not on `ArticleText`). Regexes
  `/D`; the UTF-8 checks use `/u` (`preg_match` returns `false` on invalid UTF-8 — refuse on
  anything but `0`, `ProviderDescription`'s idiom); the slug grammar is ASCII, no `/u`.
- **Exceptions** (`\DomainException`, fixed messages, no input echoed): `InvalidArticleId`,
  `InvalidArticleKind`, `InvalidArticleTitle`, `InvalidArticleLede` (`::tooLong()`, `::blank()`,
  `::containsControlCharacters()`), `InvalidArticleText`, `InvalidArticleSlug`, `ArticleSlugTaken`
  (carries the `ArticleKind` and `ArticleSlug` for the message — not a `$code` property, the
  `\Exception::$code` clash), `ArticleSlugFrozen`, `ArticleNotFound`, `ArticleNotPublished`,
  `ArticleNotDeletable`.
- **Domain events:** none (D8). No `RecordsEvents`.
- **Port `Port/ArticleRepository`:** `nextIdentity(): ArticleId`, `find(ArticleId): ?Article`,
  `isSlugTaken(ArticleKind, ArticleSlug, ?ArticleId $except): bool`, `save(Article): void` (throws
  `ArticleSlugTaken` on the unique violation), `remove(Article): void`. Clock:
  `App\Domain\Shared\Port\Clock`.

## Application layer — `App\Application\Editorial`

- **Commands** (`final readonly`, strings in, **no defaults**):
  - `DraftArticle(kind, title, slug, lede, text)`
  - `ReviseArticle(articleId, title, slug, lede, text, bool publish)` — no kind (E-1).
  - `UnpublishArticle(articleId)`, `DeleteArticle(articleId)`
- **Handlers** (each: *"no lock — Editorial reads no other context's fact (D8)"* at the call site):
  - `DraftArticleHandler` — parse in form order (kind → title → slug → lede → text) →
    `isSlugTaken(kind, slug, null)` → `ArticleSlugTaken` → `draft()` → `save()`. Returns the id.
  - `ReviseArticleHandler` — parse id (malformed → `ArticleNotFound`) → `find()` ?? `ArticleNotFound`
    → parse fields → `revise()` (E-10 first) → **only if the slug changed**,
    `isSlugTaken(kind, slug, id)` → `publish(clock->now())` when asked → `save()`. One flush.
  - `UnpublishArticleHandler` — find → `unpublish()` → `save()`.
  - `DeleteArticleHandler` — find → `assertDeletable()` → `remove()` (`ponytail:` D5).
- **Idempotency:** publish/unpublish no-ops; a double-submitted create hits E-6 on the second POST
  (the slug is taken) → 422, so no duplicate article.

## Infrastructure layer

- **Persistence** (`Infrastructure/Editorial/Persistence/Doctrine/`):
  - `mapping/Article.orm.xml` — table `editorial_article`; `id` (`editorial_article_id`,
    `<generator strategy="NONE"/>`), `kind` (`string`, 16, `enum-type`), `title`
    (`editorial_article_title`, 150), `slug` (`editorial_article_slug`, 100), `lede`
    (`editorial_article_lede`, 300), `text` (`editorial_article_text` → a `text` column), `status`
    (`string`, 16, `enum-type`), `published_at` (`datetimetz_immutable`, nullable);
    `<unique-constraint name="uniq_editorial_article_kind_slug" columns="kind,slug"/>`.
  - `Type/` — `ArticleIdType`, `ArticleTitleType`, `ArticleSlugType`, `ArticleLedeType`,
    `ArticleTextType` (extends `TextType`), registered as `editorial_<concept>` in `doctrine.yaml`;
    hydration re-parses the stored form.
  - `DoctrineArticleRepository` — implements the port (`Uuid::v7()`), not a
    `ServiceEntityRepository`; `save()` catches `UniqueConstraintViolationException` →
    `ArticleSlugTaken` (the only unique constraint besides the PK).
  - `DbalArticles` (read model, DBAL only): `findPublished()`, `published()` (D7), `forAdmin(?kind,
    ?status): list` (`id, kind, title, slug, status, published_at ORDER BY id DESC`, 1 statement),
    `findForAdmin(string $id): ?row` (every column, for the edit form and the preview). One
    `@phpstan-type` per shape.
- **`doctrine.yaml`:** block `Editorial` (`…/Editorial/Persistence/Doctrine/mapping`, prefix
  `App\Domain\Editorial\Entity`); five `dbal.types`.
- **Presentation** `Infrastructure/Editorial/Presentation/ArticleMarkdown` (D6) +
  `ImageAsAltTextRenderer` (the `NodeRendererInterface` for `Image`). Autoconfigured as a Twig
  extension.
- **HTTP** (`Infrastructure/Editorial/Http/`):
  - `ArticleSection` — `const PATTERN = 'news|articles|brands|models'`, `kindOf(string): ArticleKind`,
    `segmentOf(ArticleKind): string`. The one map between URL words and kinds.
  - `ArticleAdminController` (`#[Route('/admin/articles')]`, `#[IsGranted('ROLE_ADMIN')]`):
    `GET` `''` (`admin_article_index`), `GET|POST /new` (`admin_article_new`), `GET|POST
    /{id}/edit` (`admin_article_edit`), `POST /{id}/unpublish` (`admin_article_unpublish`, token
    `unpublish-article-{id}`), `POST /{id}/delete` (`admin_article_delete`, token
    `delete-article-{id}`). Slug: submitted, else `ArticleSlugDeriver`, else the underivable field
    error (no command). Refusals → field errors per the failure contract, 422; re-render from
    `DbalArticles` + the submitted form. Success → 303 (create, revise, publish, unpublish → edit
    page; delete → index).
  - `ArticlesController` — `GET /{section}` (`app_articles`) and `GET /{section}/{slug}`
    (`app_article`), `requirements: ['section' => ArticleSection::PATTERN]` only; no
    `#[IsGranted]`, no `access_control`. Reads `$request->query->all()` once for `page` (never
    `InputBag` typed getters).
  - **Form** `Infrastructure/Editorial/Form/ArticleFormType` — `kind` (`ChoiceType`, expanded, from
    `ArticleKind::cases()` with `label()`, **only when the `with_kind` option is true**, i.e. create),
    `title`, `slug` (`TextType`, `required: false`, `disabled` when the `slug_frozen` option is true),
    `lede` (`TextareaType`, rows 3), `text` (`TextareaType`, rows 25); `trim: false` everywhere; no
    `Length`/`Regex` constraints (VOs are the only bound); `allow_extra_fields: true` (a posted `kind`
    on edit is ignored — AC-18). Buttons `save`, and `publish` on edit when not published.
- **Templates** `templates/editorial/`: `_article.html.twig` (the shared partial: `<article
  class="article">` — `<h1>`, the `<time>` for News/General, `p.article-lede`, `div.article-body`
  with `text|article_markdown`), `show.html.twig`, `index.html.twig` (one template for the four
  sections), `admin/index.html.twig`, `admin/new.html.twig`, `admin/edit.html.twig` (form, then
  `<section aria-label="Preview">` including `_article.html.twig`). Public templates fill `head`
  (D10).
- **Layout** `base.html.twig` nav: `<a href="{{ path('app_articles', {section: 'news'}) }}">News</a>`
  after Places (D11).
- **Styles** `assets/styles/_editorial.scss` (imported by `public.scss`): `.article`,
  `.article-lede`, `.article-body` typography (`p`, `h2`–`h4`, lists, `blockquote`, `pre`
  `overflow-x: auto`, `code`), `.article-list`. No JS, no Stimulus controller → **no Dockerfile `ls`
  line, no `deploy.yml` fetch** (ADR-0027's rule applies to JS only).
- **DI** `services.yaml`: `ArticleRepository` → `DoctrineArticleRepository`; `ArticleSlugDeriver`
  with its inline `AsciiSlugger('en', [])`.
- **Dependency:** `composer require league/commonmark:^2.7` (pulls `league/config`,
  `dflydev/dot-access-data`, `nette/schema`, `nette/utils`). The image's `composer install` picks it
  up — no Dockerfile change. Deptrac's `Vendor` catch-all already grants it to Infrastructure only.

## Interface boundary & input contract

| Surface | Accepts | Rejects |
|---|---|---|
| `GET /{news\|articles\|brands\|models}` | `page` = `^[1-9][0-9]?$` ≤ 50, else dropped | past-the-end page > 1 → 404 |
| `GET /{section}/{slug}` | any string; published, matching kind, canonical slug | everything else → one 404 |
| `GET /admin/articles` | `kind` ∈ kinds, `status` ∈ statuses (strings), else dropped | anon → `/login`; non-admin 403 |
| `GET\|POST /admin/articles/new` | `article_form[kind\|title\|slug\|lede\|text\|_token]` + `save` | failure contract, 422 |
| `GET\|POST /admin/articles/{uuid}/edit` | `article_form[title\|slug\|lede\|text\|_token]` + `save` or `publish`; extras ignored | unknown → 404; failure contract, 422 |
| `POST /admin/articles/{uuid}/unpublish\|delete` | `_token` | bad token 403 (first); unknown 404; state → flash |
| `ArticleSlug::fromString` | E-5 | everything else |
| `article_markdown` filter | any `ArticleText` source | — (CommonMark has no parse errors) |

## Data & migrations

- **New table** `editorial_article` (generated by `make migration.make`): `id uuid PK`,
  `kind varchar(16) NOT NULL`, `title varchar(150) NOT NULL`, `slug varchar(100) NOT NULL`,
  `lede varchar(300) NOT NULL`, `text text NOT NULL`, `status varchar(16) NOT NULL`,
  `published_at timestamptz(0) NULL`; `uniq_editorial_article_kind_slug (kind, slug)` — serves E-6
  and the article page's lookup. No other index (D7 `ponytail:`), no FK (references nothing), no
  CHECK (the aggregate is the only writer; a hand CHECK on a mapped table re-diffs).
- **No backfill**, no existing table touched. **Migrate before or with the code.**
- **GDPR:** no personal data (no author) — not on ADR-0009's erasure list.

## Test plan

- **Domain unit (no kernel):** `ArticleTitleTest`, `ArticleLedeTest`, `ArticleTextTest`,
  `ArticleSlugTest` (AC-1…AC-4, incl. a source scan: no bare `trim(` without a character list),
  `ArticleKindTest` (AC-5), `ArticleTest` (AC-6…AC-11); `UuidIdShapeTest` ring +1;
  `EditorialIsolationTest` (AC-31, + the `templates/editorial` `|raw` scan for AC-23).
- **Rendering:** `ArticleMarkdownTest` — a plain unit test constructing the extension (no kernel)
  over AC-22's inputs.
- **Persistence:** `ArticlePersistenceTest` — save → fresh EM → load equals (text with `\t\n\r` and
  non-ASCII survives; `published_at` whole seconds); the unique index refuses a duplicate
  `(kind, slug)` and accepts the same slug in another kind.
- **Functional (DAMA):** `ArticleAdminTest` (AC-12…AC-21, AC-32; grant `ROLE_ADMIN` **before**
  sign-in; `ClearsRateLimiters` for the login), `ArticleSlugRaceTest` (AC-15 —
  `RacingArticleRepository` swapped on the **concrete** service id with `disableReboot()`),
  `PublicArticleTest` (AC-24…AC-29; 404 parity through `ReadsListingPages::normalised()`),
  `PublicLayoutTest`/nav case (AC-30), `AdminLayoutTest` widened (AC-31). An `ArticleFactory`
  (Foundry) through `draft()`/`publish()`/`unpublish()`, saved via the repository, with
  `->published(at:)` for ordering fixtures (relative to the real now — the listing-expiry lesson).
- **Performance:** statement counts only (AC-21, AC-26, AC-28) — PK/unique-index lookups and a
  seq scan over a tiny table; no benchmark.

## Risks / open questions

1. **Q1 (feature spec)** — create publishes? Default no; one line to add a `publish` button there.
2. **Body headings.** An author's `# Heading` renders a second `<h1>` under the page's title.
   Accepted — the admin writes `##`; the help text under the text field says so. Shifting levels is a
   renderer option to add if it bites.
3. **Rendering cost per view** is unmeasured; admin-sized texts on a 4-core box are microseconds to
   low milliseconds. No cache until a profile says so (D6 `ponytail:`).
4. **`post_max_size`** bounds "no cap" in practice (PHP's default 8 MB; the box's FPM ini unchanged).
   An oversized POST fails as a CSRF 422 — confusing but harmless, and no real article is 8 MB.
5. **`internal_hosts: ['muzbar.com']`** — `www.muzbar.com` links would get `rel="noopener"`; harmless.
6. **Indexing before launch** — `/` is the coming-soon stub, so crawlers reach `/news` only via the
   nav link on other pages or external links. Sitemap stays out (`ponytail:` in the roadmap).
7. **ADR work (T0):** **new ADR-0041** — *Editorial context: one `Article` with a kind, a copied
   lifecycle whose first-published date never moves, slugs unique per kind and frozen at first
   publish, Markdown rendered in Infrastructure through league/commonmark* (D1–D11 with
   alternatives: four aggregates; suffixing slugs; a redirect table; a `MarkdownPort`; stored HTML;
   `html_input: escape`; a Markdown Twig bundle such as `twig/markdown-extra` — rejected because its
   default converter configuration is not ours and one more bundle buys nothing over a 30-line
   extension). **Amendments:** **ADR-0036** (cross-reference: the lifecycle's third copy and its
   third difference, `published_at` frozen — D3), **ADR-0006** (the admin-template scan now covers
   `templates/editorial/admin/`). **Constitution §4** gains the `Editorial` row (D1). ADR-0005, -0007,
   -0009, -0016 need **no** amendment: the admin wall, persistence conventions, erasure list and
   slugger rule are applied, not changed (ADR-0041 says so).

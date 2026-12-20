# Task List: editorial-articles

> Ordered, small tasks in DDD canonical order. Each should be reviewable in < 5 minutes and is one
> commit on `feature/editorial-articles`. Run `make check` before each commit. Check off as you go.

**Status:** Approved 2026-12-20 (Q1: default — create saves a draft only).

**Rules for the whole slice:**
- Nothing under `Domain/Editorial` or `Application/Editorial` references another context — only
  `Editorial\` and `Shared\`. **Copy** `CategorySlug`'s grammar and `CategorySlugDeriver`; never
  import them.
- **No base class, trait or shared enum with `Listing`/`ServiceProvider`** for the lifecycle; the
  docblock names the two differences (no gate; `publishedAt` never moves).
- **E-10 is keyed on "ever published"** (`publishedAt !== null`), never on the current status.
- Slug collisions are **refused, never suffixed**; after a unique violation the EM is closed, so
  every admin page reads through `DbalArticles`, never the EM.
- Public reads: one statement each, status/kind/slug in SQL, one 404 for everything not public
  (admins included), a non-canonical slug issues no statement.
- The rendered body leaves only through `article_markdown`; no `|raw` under `templates/editorial/`.
- `trim($x, <explicit list>)`, never PHP's default; `trim: false` on every form text field; no
  form length constraints; no VO, exception or log line echoes input.
- No event, no limiter, no `version`, no lock (plan D8).

## Decisions & prerequisites
- [x] **T0:** `/adr` → **ADR-0041** (plan D1–D11, alternatives, consequences) + dated amendments to
      ADR-0036 (cross-reference: the lifecycle's third copy, `published_at` frozen) and ADR-0006
      (admin-template scan covers `editorial/admin/`); **Constitution §4** `Editorial` row. No code.
- [ ] **T1:** `composer require league/commonmark:^2.7` (inside `app`); `make check` green;
      `composer.lock` diff is commonmark + its four dependencies only.

## Domain — `Editorial`
- [x] **T2:** `ArticleId` (`UuidIdShape` + `InvalidArticleId`), `ArticleKind` (with `label()`),
      `ArticleStatus`.
- [x] **T3:** `ArticleTitle`, `ArticleLede`, `ArticleText`, `ArticleSlug` + their exceptions
      (explicit trim lists, `\p{Cc}` rules, `MAX_LENGTH`s; slug docblock names its Catalog twin).
- [x] **T4:** `Article` aggregate (`draft()`, `revise()` with E-10 first, `publish()` with E-9,
      `unpublish()`, `assertDeletable()`, readers, `wasEverPublished()`) + `ArticleSlugTaken`,
      `ArticleSlugFrozen`, `ArticleNotFound`, `ArticleNotPublished`, `ArticleNotDeletable`;
      docblock E-1…E-12.
- [x] **T5:** Port `ArticleRepository` (`nextIdentity`, `find`, `isSlugTaken`, `save`, `remove`).

## Application
- [x] **T6:** `DraftArticle`, `ReviseArticle` (no kind, `publish` without default),
      `UnpublishArticle`, `DeleteArticle` + handlers (form-order parsing; pre-check only on a
      changed slug, after `revise()`; publish in the same flush; `ponytail:` on delete, D5; "no lock"
      comment).

## Infrastructure
- [ ] **T7:** Five DBAL types + `Article.orm.xml` (unique constraint `uniq_editorial_article_kind_slug`)
      + `doctrine.yaml` (mapping block, types) + `DoctrineArticleRepository` (unique violation →
      `ArticleSlugTaken`) + `services.yaml` alias.
- [ ] **T8:** `DbalArticles` — `findPublished()`, `published()` (`COUNT(*) OVER ()`, per-kind order,
      `ponytail:` index), `forAdmin()`, `findForAdmin()`; one `@phpstan-type` per shape.
- [ ] **T9:** `make migration.make` → `editorial_article`; migrate dev + test; a second
      `migration.make` is empty. Persistence round-trip test lands here.
- [ ] **T10:** `ArticleMarkdown` Twig extension + `ImageAsAltTextRenderer` (plan D6 config) and
      `ArticleMarkdownTest` (AC-22) in the same commit — a security path ships with its check.
- [ ] **T11:** `ArticleSlugDeriver` (copied, max 100) + its `services.yaml` entry with its own
      `AsciiSlugger('en', [])`; `ArticleFormType` (`with_kind`, `slug_frozen` options, `trim: false`,
      `allow_extra_fields`, save/publish).
- [ ] **T12:** `ArticleAdminController` (index with filters, new, edit + preview, unpublish, delete;
      CSRF 403 first; refusal → field mapping; re-render via `DbalArticles`) + `editorial/admin/*.html.twig`
      extending `admin/layout.html.twig` + `editorial/_article.html.twig`.
- [ ] **T13:** `ArticleSection` + `ArticlesController` (index + article; canonical-slug check before
      any statement; page parsing; past-the-end 404) + `editorial/show.html.twig`,
      `editorial/index.html.twig` with the `head` block (description, `og:*`, canonical) +
      `_editorial.scss`.
- [ ] **T14:** "News" link in `base.html.twig`'s nav.

## Tests (qa)
- [ ] **T15:** Domain unit — the four VO tests, `ArticleKindTest`, `ArticleTest` (AC-1…AC-11);
      `UuidIdShapeTest` ring +1.
- [ ] **T16:** `EditorialIsolationTest` (copied from `DirectoryIsolationTest`; AC-31) with the
      `templates/editorial` `|raw`/`autoescape false` scan (AC-23); `AdminLayoutTest` widened.
- [ ] **T17:** `ArticleFactory` (through the aggregate, saved via the repository, relative dates) +
      `ArticleAdminTest` (AC-12…AC-21, AC-32) + `RacingArticleRepository` / `ArticleSlugRaceTest`
      (AC-15).
- [ ] **T18:** `PublicArticleTest` (AC-24…AC-29: meta/canonical, one 404 incl. admin and
      wrong-kind/upper-case, exactly 1 statement each, ordering, paging, empty state) + nav case
      (AC-30).
- [ ] **T19:** Mutations (a)–(aa) from AC-33, each run and recorded in the commit message.

## Docs
- [ ] **T20:** `CLAUDE.md` status entry + a short "Editorial" footgun block (*no cross-context port;
      lifecycle copied, `published_at` frozen; E-10 on "ever published"; refuse-not-suffix + DBAL
      re-render; the one `is_safe` filter and its config — strip, unsafe links, images as alt text,
      `rel="noopener"` only; non-canonical slug → 404 with no statement; migrate before or with the
      code*); `docs/roadmap.md` item 5b ticked with a one-line summary; `FORboehpyk.md` chapter
      (*a context that is content; the third lifecycle copy and why the date freezes; a rule that
      belongs to presentation, not the Domain*).

## Verify
- [ ] **T21:** `/verify` → reviewer PASS, AC-1…AC-34 checked, `make test` twice, CI-mode run green.
      **Deploy:** migrate before or with the code; no box `.env` change, no new JS, no Dockerfile or
      `deploy.yml` change.

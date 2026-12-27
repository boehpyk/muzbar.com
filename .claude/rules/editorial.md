---
paths:
  - "src/src/*/Editorial/**"
  - "src/templates/editorial/**"
  - "src/templates/listing/**"
  - "src/src/Infrastructure/Listing/Http/**"
  - "src/tests/**/Editorial/**"
---

# Editorial: articles and the gear list

**Editorial** ([ADR-0041](../../docs/adr/0041-editorial-context-one-article-with-a-kind-frozen-first-published-date-and-slug-markdown-in-infrastructure.md)):

- **Editorial imports nothing from another context** — no port, no foreign VO, no lock
  (`EditorialIsolationTest`). Articles link to Editorial's own gear list (ADR-0045).
- **The lifecycle is a third copy — never share it.** No gate (every field required at birth), and
  `published_at` is set **once**: a republish after a typo fix must not bump an old story up `/news`.
- **E-10 keys on "ever published" (`publishedAt !== null`), never on the status**, and refuses before
  any assignment. A published slug is forever — a URL fix means a new article.
- **A taken slug is refused, never suffixed.** `isSlugTaken()` is the pre-check; the unique index
  decides; a violation closes the EM, so every admin page re-renders from `DbalArticles`, never the EM.
- **The slug-taken wording lives in `ArticleSlugTaken::in()`, once** — General's label is "Article",
  so "another Article article" was the naive message. Don't rebuild it in the controller.
- **`article_markdown` is the only `is_safe` output under `templates/editorial/`**; `|raw` and
  `autoescape false` there fail `EditorialIsolationTest`. Its config is E-13: `html_input: strip` (not
  `escape`), `allow_unsafe_links: false`, an image as its alt text unless it is a stored body picture of ours (renderer above core's priority),
  `ExternalLinkExtension` with `rel="noopener"` only — no `nofollow`, no new window. Any change or
  `league/commonmark` upgrade re-runs `ArticleMarkdownTest`.
- **Body pictures** (ADR-0041/0046 amendments of 2026-12-26): `BodyPictures` is the one place that knows the directory, the URL shape and
  the snippet. Changing the directory or the shape turns every picture already in a text into its alt text. `src`, `width` and `height` come from
  the file, never from the text. The **server** writes and escapes the snippet; the script only inserts it.
- **`article_picture_controller.js` reads the answer page of `admin_article_picture`**: `[data-article-picture-snippet]` (its `value`) on a 200,
  `[data-article-picture-refusal]` (its text) on a 422, never both. `ArticleBodyPictureTest` pins it.
- **CommonMark emits `rel` before `href`** (`<a rel="noopener" href=…>`) — match the attribute, not
  the order. A `<javascript:…>` autolink renders with **no** `href`; assert no `href` carries the
  scheme, not that the text is gone.
- **The slug is parsed and must equal its canonical form before any statement** — upper-case, padded
  or malformed is the same 404 with zero queries. No route `requirements`.
- **Removing `#[IsGranted]` alone survives** — `access_control ^/admin(/|$)` still guards. A test of
  "the admin wall" must remove both locks (mutation (w)).
- **An ordering test needs a fixture the wrong order would break** — brands published in alphabetical
  order made date order and title order agree, so mutation (s) survived until the fixture was inverted.
- **`editorial_article` holds no personal data** (no author column) — not on the erasure list.
- **The header image has its own form, route and commands** (ADR-0046, `media` rules). `ReviseArticle` does not carry it,
  so saving the text keeps it. It changes in every status and never touches status, slug or `published_at` (E-15).
- **`header_image`'s JSON keys are frozen**: `key` is named in SQL by `ArticleImages::keysInUse()`. A corrupt row must
  stay a 500 (`ValueNotConvertible`), never a Domain refusal, which the upload form would show as a 422.
- **Migrate before or with the code** (`Version20261220193949`); until then the four sections and
  `/admin/articles` are 500s.

**The gear list** ([ADR-0045](../../docs/adr/0045-gear-reference-a-curated-brand-and-model-list-in-editorial-matched-by-name-on-read.md)):

- **`MatchKey` is the only "same name" rule, and it is persisted.** Never repeat it in SQL; changing it needs
  a backfill migration in the same PR (`MatchKeyTest` pins literals). It is not `AttributeLabel::key()`.
- **Suggestions find the fields by code** (`brand` choice + `model` text). A recode or a new root without both
  switches them off silently; `/admin/gear/unmatched` names each **root** that lacks either, and nothing else does.
- **`subjects`' JSON keys are frozen** and named in SQL (`DbalGear::articlesAbout()`, `anyAbout()`); match with `@>`,
  never jsonb's `?` (PDO reads it as a placeholder).
- **Revise replaces subjects; blank "About" clears them** — `ReviseArticle::$brandIds`/`$modelIds` have no default.
- **A listing matches by what it shows**: work from the rendered details, so a dormant Brand drops out and a stale
  one stays. `gearAttributes()` returns **archived options too** — the unmatched page filters them itself.
- **Suggest, never restrict**: no "unknown model" refusal, no select. `modelSuggestions` is not a LiveProp.
- **A BOM before a quoted first cell keeps its quotes in `fgetcsv`** — skip the BOM on the stream first.

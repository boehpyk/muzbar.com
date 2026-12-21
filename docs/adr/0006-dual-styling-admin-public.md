# ADR-0006: Dual styling — Tailwind for admin, hand-authored SCSS for public

- **Status:** Accepted
- **Date:** 2026-07-23
- **Refines** [ADR-0001](./0001-framework-symfony.md), which named Tailwind as the single styling choice.

## Context

Two UIs with opposite priorities:

- **Admin UI** — internal CRUD and dashboards (category/attribute schema management, moderation,
  analytics). Nobody outside sees it; **velocity and consistency** matter, bespoke design does not.
  Tailwind's utility classes are ideal here.
- **Public UI** — the marketplace and map directory that **is the brand**. A distinctive,
  non-generic look matters; the "templated Tailwind" aesthetic is a liability. Full control over the
  CSS is wanted, and hand-authoring CSS/SCSS also serves the project's DDD/Symfony **learning goal**
  (CSS architecture is worth practising deliberately).

## Decision

- **Admin UI:** **Tailwind CSS**, compiled by the standalone Tailwind CLI via
  `symfonycasts/tailwind-bundle` — **no Node**.
- **Public UI:** hand-authored **SCSS**, compiled by the standalone Dart Sass binary via
  `symfonycasts/sass-bundle` — **no Node**.
- **Asset pipeline:** Symfony **AssetMapper** (Node-free, importmap-based) serves both compiled
  stylesheets. Plain CSS would need no compiler at all; SCSS and Tailwind each add one standalone
  binary — not a Node toolchain.
- **Separation:** two entry stylesheets loaded by their respective layouts — `admin.css` (Tailwind,
  including its Preflight reset) on the admin layout, `public.css` (SCSS) on the public layout. They
  never load together, so Tailwind's reset/utilities cannot leak into public pages, and vice versa.
- **Shared design tokens:** brand colors, spacing, and typography are defined **once** as CSS custom
  properties in a single `:root` tokens file that both consume (Tailwind reads them through its theme
  config). One source of truth for the palette.

## Alternatives

- **Tailwind everywhere (ADR-0001's original):** fastest, one system — but pushes the public UI toward
  a generic utility-first look and yields less CSS-architecture learning. Rejected for the public side.
- **Plain modern CSS instead of SCSS for public:** viable — native nesting, custom properties, and
  `@layer` now cover much of what Sass offered, at **zero compile step**. Kept as a low-cost drop-in
  fallback; SCSS chosen for mixins/functions/partials and the learning value.
- **Webpack Encore / Vite (Node build):** more capable JS/asset handling, but adds a Node toolchain to
  Docker and CI. Deferred until a genuine need for a heavy client-side JS build appears.

## Consequences

- **Easy:** admin ships fast; the public side gets a bespoke, ownable design; the toolchain stays
  **PHP-only** (two small standalone binaries), fitting the one-box, cheap-and-boring philosophy and
  keeping the Docker image and CI free of Node.
- **Hard / watched:** two styling systems = two mental models and a risk of **design-token drift** —
  mitigated by the shared custom-properties tokens file. Keep each build's output scoped to its layout
  so styles don't bleed. If the public UI ever needs a rich JS build, revisit AssetMapper vs Vite.

## Amendment, 2026-11-26 — the public half built; the admin half deferred

Recorded by the `public-styles` slice (Phase 2, Search 5 of 15). The decision stands; this records how
it was carried out.

1. **Tokens are a plain-CSS file**, `assets/styles/tokens.css` (`:root` custom properties, lifted from
   the coming-soon palette plus spacing, type scale and the focus ring), `@use`d by `public.scss`.
   Plain CSS on purpose: the later Tailwind theme config can read the same file, which is what keeps
   "one source of truth for the palette" true when the second consumer arrives.
2. **The admin layout exists; admin styling does not.** `templates/admin/layout.html.twig` extends
   `base.html.twig` and **empties** its `stylesheets` and `analytics` blocks, and every
   `catalog/admin/*` template extends it (a scan test, `AdminLayoutTest`, fails on a template that
   doesn't). `base.html.twig` is the public layout, so public pages needed no edits. Tailwind and
   `admin.css` are deferred to the first slice that styles admin (roadmap: `admin-styles`).
3. **The production image compiles assets and proves it did.** Until this slice the Dockerfile's
   `production` stage never ran `asset-map:compile`, and with debug off the dev asset server is off
   too — so **every `/assets/` URL in prod was a 404** (the coming-soon stylesheet since #16, and
   `app.js`, so the ADR-0015 overlay had never run in prod; visitors got its no-JS fallback). No
   in-process test can see it: `KernelBrowser` renders `<link>` tags that nothing fetches. The stage
   now runs `sass:build && asset-map:compile && ls public/assets/styles/public-*.css`, so a missing
   stylesheet fails the build, and `deploy.yml`'s smoke check fetches `/login`'s `public-*.css` and
   requires `200 text/css`.
4. **Dart Sass is 1.69.7, pinned by `composer.lock`.** sass-bundle 0.10.0 has no version option; the
   version is the bundle's `SassBinary::VERSION`. `search_for_binary: false` stops a `sass` on `PATH`
   from substituting. Upgrading Dart Sass is a bundle upgrade. The binary is downloaded from GitHub
   at CI and image build — a GitHub outage blocks builds (accepted).
5. **sass-bundle 0.10.0 names its output after a cwd-relative `realpath()`**, so the CLI (cwd = project
   root) and FPM (cwd = `public/`) disagreed on the file name and every dev page was a 500.
   `public/index.php` now `chdir()`s to the project root first, as `bin/console` effectively runs.
   Remove it when the bundle fixes the hash.

## Amendment, 2026-12-20 — the admin-template scan covers `templates/editorial/admin/`

Recorded by `editorial-articles` ([ADR-0041](./0041-editorial-context-one-article-with-a-kind-frozen-first-published-date-and-slug-markdown-in-infrastructure.md)).
The article admin pages live in `templates/editorial/admin/` and extend `admin/layout.html.twig`
like every `catalog/admin/*` template; `AdminLayoutTest` now scans that directory too, so a new
admin template there that extends the public layout (public CSS, Umami) fails the build. The admin
half stays unstyled — the article preview included — until `admin-styles`.

## Amendment, 2026-12-21 — the admin half built (`admin-styles`)

The deferred admin half, built. The decision stands; this records how it was carried out and three
choices the owner made (2026-12-21).

1. **Tailwind v4.3.5** through `symfonycasts/tailwind-bundle` 1.x, pinned in
   `config/packages/symfonycasts_tailwind.yaml` (`tailwind:update` moves it within v4). The input is
   `assets/styles/admin.css`, built into `var/tailwind/`; there is no `tailwind.config.js` (v4 reads
   its config from the CSS). The binary is downloaded from GitHub at image build, like Dart Sass.
2. **The palette is read from `tokens.css`**, which `admin.css` `@import`s and maps into `@theme inline`
   (`ink`, `paper`, `accent`, `surface`, `rule`). The amendment of 2026-11-26's "one source of truth"
   now has its second consumer. Accent is only ever a background under ink text (5.7:1), never text on
   a light surface (2.9:1).
3. **Sources are the admin template directories only** (`source(none)` + three `@source` lines), so no
   public template can put a utility into `admin.css`. A new admin template directory adds a line.
4. **Element styles, not classes.** The admin templates stayed as they were — plain tables, forms and
   buttons — and `admin.css` styles them in `@layer base`, scoped to `main`. A Symfony form
   (`form_start()` emits `name=`) gets the accent submit; bare one-button POST forms stay plain.
5. **The admin layout is its own document** (owner: "completely separated"). It no longer extends
   `base.html.twig`: no public stylesheet, fonts, nav or analytics, by construction rather than by
   emptied blocks. It shares only `importmap('app')` and the favicon. A left menu (`nav[aria-label=
   "Admin"]`) lists Categories (attributes are reached from each category — owner) and Articles, with
   one sub-link per `ArticleKind` from `enum_cases()`, so a new kind appears without a template edit.
   A new admin section adds its menu link here.
6. **`/admin` redirects to Categories** (owner: no dashboard until there are numbers worth showing) —
   a `RedirectController` route in `config/routes.yaml`, under the same `^/admin(/|$)` rule.
7. **The image runs `tailwind:build --minify` before `asset-map:compile` and `ls`-asserts
   `admin-*.css`.** `deploy.yml` cannot fetch it (admin is behind login), so the `ls` is the only
   guard. **Every environment needs the build, `test` included**: unbuilt, AssetMapper serves the
   source and cannot resolve `@import "tailwindcss"`, so every admin render throws — tailwind-bundle's
   test-env non-strict mode does not help. CI and `make test` run `tailwind:build` beside `sass:build`;
   a fresh dev checkout needs `make tailwind`. (First pushed without the CI step: 110 red tests, while
   a dev box with a stale `var/tailwind/` was green.)

### Amendment, 2026-12-21 — two more admin template dirs ([ADR-0042](./0042-moderation-a-roles-act-beside-ownerships-a-taken-down-state-a-moderator-never-makes-anything-public.md))

`admin.css` gains `@source` lines for `templates/directory/admin` and `templates/listing/admin`;
`AdminLayoutTest` scans both.

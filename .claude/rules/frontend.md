---
paths:
  - "src/assets/**"
  - "src/templates/**"
  - "src/importmap.php"
  - "src/public/index.php"
  - "docker/php/Dockerfile"
  - ".github/workflows/**"
  - "src/tests/Functional/PublicStyles/**"
---

# Styles, AssetMapper, Stimulus

- **Every public page renders through sass-bundle, so no `var/sass/` = a 500 on every page** (dev and
  test: "run sass:build"). `make test` and CI build it first; a fresh dev checkout needs `make sass`.
- **`public/index.php` `chdir()`s to the project root** — sass-bundle 0.10.0 names its output after a
  cwd-relative `realpath()`, so FPM (cwd `public/`) and the CLI disagreed and dev 500'd. Run
  `sass:build` from the project root too. Remove the `chdir` when the bundle fixes it.
- **Never `asset-map:compile` in the dev checkout** — `public/assets/` then shadows the dev asset
  server and dev serves stale CSS. Only the image build compiles. **An in-process test cannot see a
  missing asset** (it renders the `<link>`, nobody fetches it): prod 404'd every asset for months
  while green. The Dockerfile `ls` and `deploy.yml`'s stylesheet fetch are the guards.
- **`url()` in a Sass partial resolves relative to the entry file** (`public.scss`), not the partial.
- **No `var/tailwind/` = a 500 on every admin page, in every env including `test`** (AssetMapper
  cannot resolve `@import "tailwindcss"` in the source). CI and `make test` build it; a local green run
  proves nothing if `var/tailwind/` is left over — delete it to reproduce CI.
- **Admin styling is Tailwind, public is SCSS — never cross them.** `admin.css` scans only the admin
  template dirs (a new one adds an `@source` line) and only `admin/layout.html.twig` links it. A new
  admin section adds its link to that layout's menu. Read `kind` (or any query value) there with
  `query.all()`, never `query.get()` — `?kind[]=x` 500'd every admin page until a test caught it.
- **A page under `base.html.twig` gets Umami.** A page with a token in its URL, or a custom error page,
  must empty `{% block analytics %}`. A new admin template must extend `admin/layout.html.twig`.
- **Stimulus and the live controller exist in prod only because the image builds them** —
  `composer install`'s `importmap:install` auto-script (`assets/vendor/` is gitignored) and then
  `asset-map:compile`. The Dockerfile `ls`-asserts `stimulus.index-*.js` and `live_controller-*.js`,
  and `deploy.yml` fetches the live controller's URL from `/login`'s importmap (it is `fetch: lazy`,
  so never modulepreloaded). **A new Stimulus controller or importmap package adds its own `ls` line**
  — no in-process test fetches what it renders (the public-styles lesson again).
- **`importmap:require` rewrites `importmap.php` and strips `declare(strict_types=1)`.** Put it back
  after every `importmap:require`/`remove`, or php-cs-fixer fails the build.
- **`[hidden]` needs `display: none !important` in `_base.scss`** — `button { display: inline-flex }`
  beats the browser's own rule, so a `hidden` control showed with JS off (found by hand-check, not the
  suite: no in-process test computes CSS). `PublicLayoutTest` pins the rule; never drop `!important`.
- **`_photo_gallery.html.twig` and `_photo_manager.html.twig` serve listings and places.** They know no context, route or
  directory: the caller prepares each photo and includes them `with_context = false`. A `listing_*` name in one, or in
  `templates/directory`, breaks `DirectoryIsolationTest`.
- **`photo_upload_controller.js` reads the edit page as its answer**: the `body` target in `_photo_manager.html.twig`, a file input
  in it exactly when there is room, and `.flash-success` / `.flash-error` from `base.html.twig`. Renaming any of them breaks
  uploads silently; `PhotoUploadContractTest` is the guard. Never fetch with `redirect: 'manual'`: the flashes would pile up.
- **`article_picture_controller.js` reads its answer page the same way** (contract: `editorial`). Its `document.execCommand('insertText')` is
  deprecated and deliberate: the only insertion that keeps Ctrl+Z. Do not "modernise" it to `setRangeText()`, which is the fallback.
- **`multiple` never goes in the HTML of an upload field**: the script sets it. Without the script PHP keeps only the last file.

# Task List: admin-users

> Ordered, small tasks in DDD canonical order. One commit each on `feature/admin-users` (admin-moderation
> is merged, `3247315`). `make check` before each commit. Paths under `src/` unless they start with `docs/`.

## Decision record
- [x] T0: `/adr` → `docs/adr/0043-…md` (account administration on the web; roles stay on the console;
      I-30; I-27 narrowed) + amendments in `docs/adr/0005-…md` (2026-11-14 point 2: roles only) and
      `docs/adr/0014-…md` (I-27 wording, `passwordDiscarded`).

## Domain
- [x] T1: `src/Domain/Identity/Entity/User.php` — `registerByAdmin()` (I-30), I-27 wording in the class
      docblock, `linkOAuthIdentity()` sets `$passwordDiscarded = $this->hasPassword()`.
      Tests: `tests/Unit/Domain/Identity/Entity/UserRegisterByAdminTest.php`, `UserOAuthTest.php` extended.

## Application
- [x] T2: `src/Application/Identity/Command/CreateUserAccount.php` +
      `src/Application/Identity/Handler/CreateUserAccountHandler.php`.
      Test: `tests/Integration/Identity/CreateUserAccountHandlerTest.php`.

## Infrastructure
- [ ] T3: `src/Infrastructure/Identity/Persistence/Doctrine/DbalUsers.php` (`page()`, `find()`; escaped
      `ILIKE … ESCAPE '\'`; never selects the hash or identities). Test: `tests/Integration/Identity/DbalUsersTest.php`.
- [ ] T4: `src/Infrastructure/Identity/Form/CreateUserFormType.php` + `CreateUserFormData.php`;
      `src/Infrastructure/Identity/Http/Controller/UserAdminController.php` (five routes, `Requirement::UUID`,
      CSRF first, `q`/`page` parsing); `templates/identity/admin/{index,show,new}.html.twig` (no `kind`
      variable; roles read-only + the `grant-role` console line; links to `?seller=`/`?owner=`).
- [ ] T5: `templates/admin/layout.html.twig` — **Members → Users** menu item, header comment lists
      `identity/admin/`; `assets/styles/admin.css` — `@source "../../templates/identity/admin";`.
- [ ] T6: `templates/admin/_pager.html.twig` (include: `route`, `filters`, `page`, `perPage`, `total`);
      use it in `templates/directory/admin/index.html.twig`, `templates/listing/admin/index.html.twig` and
      `templates/identity/admin/index.html.twig` (drop both `ponytail:` comments);
      `templates/directory/admin/show.html.twig:15` and `templates/listing/admin/show.html.twig:17` — id →
      `path('admin_user_show', …)`.

## Tests
- [ ] T7: `tests/Functional/Admin/AdminUsersTest.php` (AC-1…AC-3, AC-10 GETs),
      `AdminCreateUserTest.php` (AC-4…AC-7, one-client end-to-end), `AdminUserActionsTest.php` (AC-8…AC-10),
      `AdminUserPrivacyTest.php` (AC-11); extend `tests/Functional/PublicStyles/AdminLayoutTest.php`
      (`identity/admin` ≥ 3, menu cases) and `tests/Functional/Admin/AdminPlacesTest.php` /
      `AdminListingsTest.php` (AC-12 links, AC-13 pager). Run AC-14 (a)–(k), record each in the PR.

## Close-out
- [ ] T8: `/verify`; CLAUDE.md status line + an *Account admin* footgun block (no role edit on the web;
      I-27 narrowed; admin calls to the reset handler still hit I-21); `FORboehpyk.md`; `docs/roadmap.md`
      line 545.

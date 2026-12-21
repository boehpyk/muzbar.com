# Task List: admin-users

> One commit each on `feature/admin-users` (after admin-moderation is merged). `make check` before each.

- [ ] T0: `/adr` ADR-0043 + ADR-0005 amendment.
- [ ] T1: Domain — `User::registerByAdmin()` (I-30).
- [ ] T2: Application — `CreateUserAccount` + handler.
- [ ] T3: Infrastructure — `DbalUsers` (page, find; escaped `ILIKE`).
- [ ] T4: `UserAdminController` + `templates/identity/admin/*` + `@source` + menu **Members**.
- [ ] T5: Extract `admin/_pager.html.twig`; admin-moderation owner/seller ids link to accounts.
- [ ] T6: Tests — Domain (T1), list/search/show, create (incl. one-client end-to-end), actions, privacy,
      layout scan; run the AC-13 mutations.
- [ ] T7: `/verify`; CLAUDE.md status line, FORboehpyk.md, roadmap.

# Task List: admin-delete-listing

> One commit per task on `feature/admin-delete-listing`. The commit hook runs `make check`.

- [x] T1: ADR-0042 amendment (D1–D6), and a line in ADR-0044 that D6 closes the late-save gap.
- [x] T2: `writeValues()` refuses a missing row, with its test (AC-8, mutation (i)). A fix on its own.
- [x] T3: Port method, exception, command, handler and `remove()`, with their tests (AC-1, 2, 3, 5, 8, 9, 10).
      The port method lands **with** its adapter.
- [x] T4: Enquiry counts in `DbalAdminListings::find()`, route, controller and template, with HTTP tests
      (AC-1, 4, 5, 6, 7, 11).
- [x] T5: Mutations (a)–(l) (AC-12).
- [x] T6: CLAUDE.md, FORboehpyk.md, roadmap; `/verify`; archive this spec.
- [ ] T7 (owner, after deploy): delete the two "Test" listings in production, then "Drive", then "Guitar effects".

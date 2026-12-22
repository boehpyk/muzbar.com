# Task List: identity-erasure

> One commit each on `feature/identity-erasure` (after admin-users is merged). `make check` before each.

- [x] T0: `/adr` ADR-0044 + amendments ADR-0009, ADR-0010, ADR-0012, ADR-0019; docs/infrastructure.md
      §*Erasure* (residuals, backups).
- [x] T1: Write `ErasureCompletenessTest` **first** (red: nothing erases yet) — the scan defines done.
      Committed with T7: every commit is green.
- [x] T2: Domain — `PersonalDataHolder`, `QueuedMail`, `UserRepository::erase()`, `User::assertErasable()` (I-31).
- [x] T3: Application — `EraseUser` + handler.
- [x] T4: Holder adapters — Notification, Listing (holdSteady, values before listings), Directory; tag.
- [x] T5: Identity — `DbalQueuedMail` (+ `MessengerBodyShapeTest`), `DoctrineUserRepository::erase()`.
- [x] T6: `UserAdminController::erase()` + the confirmation form.
- [x] T7: Tests — AC-1…AC-11, `IdentityIsolationTest`; run the AC-12 mutations.
- [x] T8: `/verify` (docs done): CLAUDE.md (an *Erasure* footgun block: a new table keyed by a user id needs its
      holder — the scan will say so), FORboehpyk.md, roadmap.

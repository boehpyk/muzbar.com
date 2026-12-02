# Task List: listing-renewal-reminder

> Ordered, small tasks in DDD canonical order. Each should be reviewable in < 5 minutes and is one
> commit on `feature/listing-renewal-reminder`. Run `make check` before each commit. Check off as you go.

**Status:** Approved 2026-12-02 (Q1–Q7 defaults) — ready for `/implement`.

**Rules for the whole slice:**
- **A reminder is never persisted with `save()`.** Only `saveRenewalReminder()`'s compare-and-set
  writes `renewal_reminded_for`, and nothing else writes it (D5). `save()` would revert a seller's
  concurrent edit of their details.
- **Claim, then mail, inside `holdSteady()`** — one transaction with the Doctrine queue (D6). Never
  mail before the claim; never outside the closure.
- **"Now" is the `Clock`'s, read once per run, bound as `:now`.** Never `now()` (ADR-0031 D4).
- **Due is inclusive at both ends**: live at `expires_at = :now`, due at `expires_at = now + 3 d`.
  Test both sides of every boundary.
- **No token, no new route, no event, no lock, no new Compose service.**
- **DAMA does not roll back Redis**: every test touching the command or `/health/ready` clears the
  heartbeat key in `setUp()`. Run `make test` twice.

## Decisions & prerequisites
- [x] **T0:** `/adr` → **ADR-0032** (D1–D10, alternatives, consequences), plus dated 2026-12-02
      amendments: ADR-0012 (d.5 — Scheduler for in-app recurring work; its four objections answered;
      the deferred prune cron may join the schedule at activation), ADR-0010 (a Doctrine-transport
      enqueue inside a writer's transaction commits with it), ADR-0031 (L-32/L-33; the selection is
      the fourth copy of "live"), ADR-0019 (a system write of a `Listing` is a claim under
      `holdSteady()`, not `save()`). Constitution §4 table rows for Listing/Notification (Q3), in
      its own commit with the reason. No code.

## Domain — `Listing`
- [x] **T1:** `Listing`: `RENEWAL_REMINDER_DAYS = 3`, `renewalRemindedFor` + reader (null in
      `draft()`), `renewalReminderDueBy()`, `remindToRenew()` (L-32, L-33); EXPIRY CONTRACT docblock
      extended with the "claim, never `save()`" warning.
- [x] **T2:** Ports: `ListingRepository` gains `dueForRenewalReminder()`,
      `countDueForRenewalReminder()`, `saveRenewalReminder()` (docblocks per D5/D9); new
      `Port/RenewalReminders::send(Listing)`.

## Application
- [x] **T3:** `SendRenewalReminders` (`int $limit`, no default), `RenewalReminderRun`,
      `SendRenewalRemindersHandler` — one `Clock` read, the D6 closure with its comment naming
      `SendEnquiryHandler`/`AnswerEnquiryHandler`, the D8 `ponytail:` at the loop.

## Infrastructure
- [ ] **T4:** `Listing.orm.xml` field + `make migration.make` (header comment, no backfill). Migrate
      dev and test; a second `make migration.make` is empty.
- [ ] **T5:** `DoctrineListingRepository`: the three methods (explicit `DATETIMETZ_IMMUTABLE`
      binding, `ORDER BY expires_at, id`, detach after the claim, the D9 `ponytail:` on indexing).
      Existing fakes/doubles of `ListingRepository` in tests get the methods.
- [ ] **T6:** `RenewalRemindersForListing` in `Infrastructure/Identity/Integration/` + the two
      `email/renewal_reminder.*.twig` templates + the `services.yaml` alias.
- [ ] **T7:** `RemindRenewalsCommand` + the `renewal_reminders` Monolog channel (added to the
      `pruning` handler's channels and excluded from `main` in `prod` and `test`).
- [ ] **T8:** `HealthController::renewalRemindersStatus()` (`stale` first; body only).
- [ ] **T9:** `composer require symfony/scheduler:7.4.*`; move the recipe's `src/Schedule.php` to
      `Infrastructure/Scheduling/DefaultSchedule.php` with the anchored hourly `RunCommandMessage`
      (D1); `deptrac --fail-on-uncovered` green.
- [ ] **T10:** `docker-compose.yml`: worker consumes `scheduler_default async` (comment updated).
      Dev hand-checks, recorded in the commit message: `debug:scheduler` lists the task; a worker
      started at :20 logs a run at :23; with the worker stopped, a hand run leaves the mark and the
      `messenger_messages` row together (D6).

## Tests (qa)
- [ ] **T11:** Domain unit `ListingRenewalReminderTest` — AC-1…AC-3.
- [ ] **T12:** Integration — selection (AC-4), claim (AC-5 with `QueryRecordingStatement`), column
      shape (AC-15), `SendRenewalRemindersHandlerTest` (AC-6, AC-8), `CategoryTreeLockTest` case +
      throwing-double rollback (AC-7).
- [ ] **T13:** Functional — mail (AC-9 incl. log scan), link (AC-10), command (AC-11, new
      `ClearsRenewalReminderState` trait), health (AC-12, `MovableClock`), schedule (AC-13);
      `ListingIsolationTest` clock scan widened to `DoctrineListingRepository.php` (AC-14).
- [ ] **T14:** Mutations (a)–(s) from AC-16. Run each and record the result in the commit message.

## Docs
- [ ] **T15:** `docs/infrastructure.md` §*Listing: renewal reminders* — what runs (Scheduler in
      `messenger-worker`, hourly :23 UTC), hand run (`make console cmd="muzbar:listing:remind-renewals
      --limit=50"`), the health field and the **second external keyword monitor**
      (`"renewal_reminders":{"stale":true`), the first-deploy wave from item 11's backfill (check
      `overdue` → 0 within a few hours), "worker stopped = no reminders and no mail", and the
      Redis heartbeat key list (beside pruning's).
- [ ] **T16:** `CLAUDE.md` status entry + a short footgun block: claim, never `save()`; claim then
      mail inside `holdSteady()` (and why it breaks if `async` leaves PostgreSQL); the `from` anchor
      on the recurring message; the recipe's `src/Schedule.php`; the new Redis key and trait; the
      fourth copy of "live"; the new channel's handler. `docs/roadmap.md`: tick item 12. `FORboehpyk.md`
      chapter: "the background job that could have reverted your edit", and "idempotency keyed on
      the thing that changes".

## Verify
- [ ] **T17:** `/verify` → reviewer PASS, AC-1…AC-17 checked, `make test` twice, CI-mode run green.

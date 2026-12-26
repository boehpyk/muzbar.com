# ADR-0032: Renewal reminders — Symfony Scheduler in the existing worker; the aggregate decides, a compare-and-set claims, the mail commits with it

- **Status:** Accepted
- **Date:** 2026-12-02
- **Established by** the `listing-renewal-reminder` slice ([spec](../specs/archive/listing-renewal-reminder/feature-spec.md)
  Q1–Q7; [plan](../specs/archive/listing-renewal-reminder/technical-plan.md) D1–D10; owner accepted every
  recommendation, 2026-12-02) — Phase 2 item 12.
- **Amends** ADR-0010, ADR-0012 (decision 5), ADR-0019 and ADR-0031 — see the dated 2026-12-02
  amendments at the foot of each. **Amends Constitution §4**'s bounded-context table (Listing gains
  the renewal reminder; Notification narrows to its alert mail), in its own commit (§9).

## Context

PRD §6: *"The system triggers an automated email warning 3 days prior, providing a single-click
renewal hyperlink to extend visibility by another 30-day block."* ADR-0031 made expiry a predicate on
a stored `expires_at` and deliberately introduced no recurring work, leaving ADR-0012 d.5 (cron vs
Scheduler) open for this slice. Forces:

- **This is the first recurring job that does something a user notices when it fails.** If it stops,
  sellers' gear silently leaves search. The repository's one cron line (pruning) has **never been
  installed** (roadmap §Last).
- **A background writer races sellers.** `DoctrineListingRepository::save()` rewrites every attribute
  value from the loaded copy (ADR-0020 d.2), and the shared tree lock does not exclude a seller's
  revise. A job that loads, marks and `save()`s would revert an edit committed in between.
- **Two writes per listing — a mark and a mail.** ADR-0009 makes every slice choose an order and live
  with its crash window.
- **"One click" without a credential in a mailbox.** Mail scanners prefetch links (ADR-0011); no GET
  may change state for a signed-in user (ADR-0015).

## Decision

1. **Recurring work runs on Symfony Scheduler, consumed by the existing `messenger-worker` (D1, Q1).**
   One schedule (`default`, `Infrastructure/Scheduling/DefaultSchedule.php` — the Flex recipe's
   `src/Schedule.php` sits outside the layers and fails Deptrac) holding one
   `RecurringMessage::every('1 hour', new RunCommandMessage('muzbar:listing:remind-renewals'),
   from: '2026-01-01T00:23:00+00:00')`. **The `from` anchor is load-bearing:** the worker restarts
   hourly (`--time-limit=3600`), and an unanchored `every()` counts from the worker's start, so it
   could never fire. Not stateful: a missed tick is not replayed, because the selection is "due and
   not reminded", not "due this hour". The worker consumes `scheduler_default` **before** `async`, so
   a mail backlog cannot starve the tick. **The schedule is code** — in git, reviewed, switched on by
   the deploy. The console command stays the one entry point; a hand run is the same code.
2. **"Reminded for this period" is a column holding the `expires_at` it warned about (D2).**
   `listing_listing.renewal_reminded_for timestamptz(0) NULL`, mapped on `Listing`. Equality means
   "this period is reminded". `renew()` moves `expiresAt` strictly forward, so **a new period starts
   with no reset code** — the mark just stops matching. One column; nothing to prune or erase.
3. **The link goes to "Your listings"; no token, no new route (D3, Q2).** `<DEFAULT_URI>/sell/drafts`.
   `^/sell(/|$)` is protected, so a signed-out seller is sent through sign-in and returned there
   (ADR-0015's target path); Renew is the existing CSRF-protected POST (L-31). A prefetching scanner
   gets a 302 to `/login`. PRD §6's "single-click" reads as *one click on Renew, after signing in if
   signed out*.
4. **The reminder belongs to `Listing` (D4, Q3).** Its only state is a fact about one listing's
   current period and its selection is a predicate on Listing's own columns. Constitution §4 is
   amended: Listing owns "30-day lifecycle, including its renewal reminder"; Notification owns "saved
   searches + their alert mail". The mail's adapter, `Infrastructure/Identity/Integration/
   RenewalRemindersForListing`, implements Listing's port `RenewalReminders::send(Listing)` — a port
   that delivers, never one that returns an address (ADR-0030 d.4). No `Reply-To`.
5. **The aggregate decides; the write is a compare-and-set of one column, never `save()` (D5).**
   `Listing::remindToRenew($now): bool` decides **L-32** (due: live, `expiresAt ≤ now + 3 d`,
   `renewalRemindedFor ≠ expiresAt`) and records **L-33** (once per period:
   `renewalRemindedFor = expiresAt`). `ListingRepository::saveRenewalReminder()` runs
   `UPDATE … SET renewal_reminded_for = :for WHERE id = :id AND status = 'published' AND expires_at =
   :for AND renewal_reminded_for IS DISTINCT FROM :for`, returns whether one row changed, then
   **detaches** the entity. The `WHERE` restates the facts the decision was made on; if any moved, the
   claim refuses. ADR-0016's rule with a twist: *the aggregate decides on facts; the claim, not a
   lock, makes them true at write time.*
6. **Claim, then mail, both inside `holdSteady()` — a third answer to ADR-0009's ordering rule (D6).**
   `holdSteady()` is one DBAL transaction on `default`, and the `async` transport is
   `doctrine://default` — the enqueue is an `INSERT` on the same connection. **In production the mark
   and the queued mail are one commit**: no crash window. The order is chosen for the day the
   transport leaves PostgreSQL (or `test`, where mail is `sync`): claim first, so the only leftover is
   "mail sent, commit failed" → one duplicate reminder (benign). Mail first would send a wrong mail on
   every raced renew, not only on a crash. The call site names `SendEnquiryHandler` (save → relay) and
   `AnswerEnquiryHandler` (relay → save) and says why this is neither. ADR-0021 d.5 ("dispatch after
   `holdSteady()` returns") is about domain events and is untouched — there is no event here.
7. **No Redis run lock (D7).** Two overlapping runs select the same ids; the claim lets exactly one
   mail each listing. ADR-0012 d.7 called its lock politeness; here even that is unneeded.
8. **A failure aborts the run; no per-listing catch (D8).** The command throws → `RunCommandFailedException` →
   `critical` (twice: `console` and `messenger` channels) → Sentry; no heartbeat; `overdue` grows. A
   failed tick is **not retried and never lands in `failed`** (`scheduler_default` has no retry
   strategy or failure sender); the next hourly tick is the retry. **Ceiling** (`ponytail:` at the loop): one
   poison row, sorted first by `expires_at`, blocks later rows until fixed.
9. **Selection and signals (D9).** `:now` from the `Clock`, read once per run, bound — never `now()`
   (ADR-0031 d.4). `:due_by = Listing::renewalReminderDueBy($now)` (the Domain computes the lead).
   The selection is **the fourth copy of "live"** (ADR-0031 d.3), ordered `expires_at, id`, bounded by
   `--limit` (default 500, one batch; `truncated` when full, exit 0, the next hour continues). No
   index (`ponytail:` names a partial index on `(expires_at) WHERE status = 'published'`). Silence is
   signalled ADR-0012 d.7's way: an **`overdue`** count (due for over 3 hours and unreminded), a Redis
   heartbeat `listing:renewal_reminders:last_run` (stale after 10 800 s), and **one INFO line per run**
   on a `renewal_reminders` channel routed to the `pruning` handler and excluded from `main`.
   `/health/ready` gains `jobs.renewal_reminders = {stale, last_run, age_seconds, overdue}`, `stale`
   first, body only.
10. **No domain event, no value object, no exception (D10).** Nothing listens and the mail is the use
    case (ADR-0030 d.5). The lead (`RENEWAL_REMINDER_DAYS = 3`, `< LIFETIME_DAYS`) is a constant, the
    mark an instant. `remindToRenew()` answers false when not due — the job's normal case is not an
    exception.

## Alternatives

- **Host cron (ADR-0012's pattern).** Nothing to install — but the line lives outside git, and the one
  such line we have was never installed. "Gear silently disappears" is a worse failure to leave to
  memory than pruning. Rejected.
- **Scheduler in its own Compose service.** Isolation from mail, at the price of a second daemon to
  deploy, prove and watch — ADR-0012 d.5's main objection, which still holds for this option.
  Rejected.
- **`renewal_reminded_at` (when).** Needs a reset on renew, or re-derives the lead in SQL. Rejected.
- **A `listing_renewal_reminder` table.** History nobody asks for; grows forever; unmapped-table
  footguns (ADR-0020); one more erasure-list entry. Rejected.
- **A signed URL that renews without sign-in.** The first unauthenticated write route; a forwardable
  bearer capability; a second door around L-6. Rejected (revisit if sellers drop at sign-in).
- **A token aggregate (ADR-0011's shape).** A table, hashing, lifetime, pruning and a page for "keep
  my ad up 30 more days". Rejected.
- **A Notification context owning the reminder.** A port into Listing for the same predicate plus its
  own mark table — roughly double the code for no new concept. Item 13 creates Notification for
  `SearchAlert`, where the subscriber's intent is a real aggregate. Rejected.
- **`save()` the marked listing.** Silently reverts a seller's concurrent edit of their details.
  Rejected; this is the slice's central lesson.
- **Mail, then claim.** A raced renew gets a wrong mail every time. Rejected.
- **A Redis run lock; a per-listing catch.** Unneeded (the claim) and premature (no poison row seen).

## Consequences

- **Easy:** the schedule ships with the image and is on after every deploy; overlapping or repeated
  runs are harmless; a renew needs no code to reset the reminder; in production the mark and the
  queued mail cannot disagree; the deferred pruning cron can join the schedule with one line when it
  is activated (ADR-0012 amendment).
- **Hard / watched:**
  - **Enqueue atomicity relies on `async` being `doctrine://default`** (ADR-0010 amendment). Moving
    the transport off PostgreSQL must re-read the call site; the order keeps the result benign.
  - **A reminder is never persisted with `save()`.** A future system write of a `Listing` follows the
    same shape (ADR-0019 amendment).
  - **Four copies of "live"** now — a fifth reader must add it (ADR-0031 amendment).
  - **Every kernel boots `symfony/scheduler`**; the tick shares a consumer with mail; a deploy kills a
    run mid-listing (no `pcntl`) — one transaction rolls back, the next run continues.
  - **No reminders and no mail while the worker is down.** `jobs.messenger`, `jobs.renewal_reminders`
    and a second external keyword monitor (`"renewal_reminders":{"stale":true`) report it; noticing
    still needs someone to look.
  - **Item 11's backfill expires every old listing in the same second**, so the first due hour
    truncates at 500 and drains over the following hours.
  - **Another Redis key DAMA does not roll back** — tests clear it (`ClearsRenewalReminderState`).

### Amendment, 2026-12-25 — a second scheduled job ([ADR-0046](./0046-images-files-in-a-volume-behind-a-port-per-context-processed-by-gd-in-the-request.md))

`muzbar:media:sweep` runs daily at 03:41 UTC from the same schedule, anchored for the same reason (decision 1).
It has no heartbeat: a failing run reaches Sentry as `critical`, a missed day is harmless, and a sweep that
silently never runs costs only disk space, which `/health/ready` reports.

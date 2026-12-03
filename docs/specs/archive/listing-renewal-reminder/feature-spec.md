# Feature Spec: listing-renewal-reminder

> The *what & why*. Disposable: it dies once the feature ships and its behaviour lives in tests +
> code. Make it **executable** (measurable, enumerated), not pretty. Must not contradict the
> [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `listing-renewal-reminder`, Phase 2 item **12 of 15**, the second of the two "30-day
  ad lifecycle" slices (item 11, `listing-expiry`, shipped `expires_at`, *live* and renew).
- **Bounded context(s):** **`Listing`** owns it: the `Listing` aggregate gains one fact
  (`renewalRemindedFor`) and one method (`remindToRenew()`), there is one new command + handler and
  one new port. **`Identity`**: one Infrastructure adapter for that port (the address never leaves
  it — ADR-0030's `Relay` shape). **`Catalog`**, **`Search`**: no change. **Notification**: not
  created here — see Q3 (a Constitution §4 wording amendment).
- **Related PRD items:** §6 (*"The system triggers an automated email warning 3 days prior,
  providing a single-click renewal hyperlink to extend visibility by another 30-day block"*), §3
  (Individual User may *"renew"*), §8 validation #3 (spam-filter clearance — item 15, not here).
- **Governing ADRs:** [ADR-0008](../../adr/0008-domain-events-recorded-on-the-aggregate.md) (no event
  here, argued), [ADR-0009](../../adr/0009-email-verification-tokens-modelled-in-the-domain.md)
  (two writes, a deliberate order — a third answer here),
  [ADR-0010](../../adr/0010-event-delivery-and-transactional-mail.md) (mail through the Doctrine
  queue; **amended**), [ADR-0011](../../adr/0011-password-reset-challenges-modelled-in-the-domain.md)
  (mail scanners prefetch links — a GET must not act),
  [ADR-0012](../../adr/0012-challenge-retention-and-recurring-background-work.md) (d.5 cron vs
  Scheduler — **re-opened and amended**; d.7 a silent job must prove it ran),
  [ADR-0015](../../adr/0015-intended-action-redirect-and-login-overlay.md) (the entry point stashes
  the intended action; no GET changes state for the signed-in user),
  [ADR-0019](../../adr/0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md)
  (d.5 every write of a `Listing` inside `holdSteady()`),
  [ADR-0021](../../adr/0021-listing-lifecycle-in-the-aggregate-completeness-on-public-writes-dispatch-after-commit.md),
  [ADR-0030](../../adr/0030-seller-contact-relay-an-enquiry-in-listing-relayed-through-a-port-that-delivers.md)
  (a port that delivers), [ADR-0031](../../adr/0031-listing-expiry-a-predicate-on-a-stored-instant-renew-rechecks-like-publish.md)
  (L-29…L-31, `:now` from the `Clock`; **amended**: a fourth copy of "live"), and **ADR-0032** (new,
  task T0).
- **Status:** Approved by the owner 2026-12-02 — Q1–Q7 all take the recommended default
- **Date:** 2026-12-02

> **What this slice teaches, beyond the feature.**
>
> 1. **A background writer must not write what it did not read under a lock.** `save()` rewrites a
>    listing's attribute values from the copy it loaded. A job that loads a listing, marks it and
>    `save()`s it would silently revert a seller's edit committed in between. So the job's write is a
>    **compare-and-set** of its one column, conditioned on the row still being the row it decided
>    on. The aggregate decides; the write refuses if the facts moved.
> 2. **Idempotency keyed on the thing that changes.** "Reminded for this period" is stored as *the
>    `expires_at` it warned about*. A renew moves `expires_at`, so a new period starts with no reset
>    code at all — nothing clears the mark, the mark just stops matching.
> 3. **Two writes in one database are one write.** Messenger's Doctrine transport is a row in the
>    same PostgreSQL. Enqueue the mail inside the transaction that marks the listing, and the crash
>    window ADR-0009 makes every slice choose between closes. Then ask what happens the day the
>    transport leaves the database — and order the two writes so the answer is still benign.
> 4. **The laziest honest "one click".** The link opens "Your listings", where Renew is already one
>    POST button, behind the sign-in overlay that already remembers where you were going. No token,
>    no table, no new route — and a mail scanner fetching the link changes nothing.

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Renewal reminder** | The one mail per expiry period that tells a listing's seller it stops being public on a date, and how to renew. | an enquiry (ADR-0030); a search alert (item 14) |
| **Reminder lead** | 3 days. A domain constant (`Listing::RENEWAL_REMINDER_DAYS`), not configuration. | the lifetime (30 days) |
| **Due** (for a reminder) | Live (L-30), `expiresAt ≤ now + 3 d`, and not yet reminded for this `expiresAt`. | expired (not live) |
| **Period** | One value of `expiresAt`. Publish starts one, renew starts the next; withdraw ends none. | a calendar month |
| **Reminded for** | `renewalRemindedFor`: the `expiresAt` the last reminder warned about. Equal to `expiresAt` ⇔ this period has been reminded. | a "sent at" timestamp — it is *which period*, not *when* |
| **Claim** | The compare-and-set that writes `reminded for`: succeeds only if the row's status and `expires_at` are still the ones the aggregate decided on. | a lock |
| **Run** | One execution of `muzbar:listing:remind-renewals`, hourly, by the Scheduler or by hand. | a Messenger message handling |

## User story

As a **gear seller**, I want **an email three days before my listing stops being public, with a link
to renew it** so that **my gear doesn't silently disappear from search while it is still for sale**.

## In scope

- **`renewal_reminded_for timestamptz(0) NULL`** on `listing_listing`, mapped on `Listing`.
- **L-32 / L-33** on the aggregate: `remindToRenew($now): bool`.
- **`muzbar:listing:remind-renewals [--limit=500]`**: selects due listings (bounded), claims each and
  queues one mail per claim, logs one INFO line per run on a `renewal_reminders` channel, writes a
  Redis heartbeat.
- **Symfony Scheduler**: `symfony/scheduler`, one schedule with one recurring message (run that
  command, hourly at :23), consumed by the **existing** `messenger-worker` (no new Compose service).
- **The mail**: to the seller only, no `Reply-To`; subject and body name the listing's title and
  expiry date and link to "Your listings" (`/sell/drafts`, absolute).
- **`/health/ready`** body gains `jobs.renewal_reminders = {stale, last_run, age_seconds, overdue}`.
- Runbook section in `docs/infrastructure.md`; ADR-0032 + amendments.

## Non-goals (explicit, hold the line)

- **No token link, no unauthenticated renew route, no new renew page** (Q2). The link goes to the
  existing "Your listings"; renew stays the existing signed-in POST. `GET /sell/drafts/{id}/renew`
  stays 405.
- **No "your listing has expired" mail**, and no reminder for a listing that is already expired when
  a run first sees it (Q5).
- **No digest** — one mail per listing, not per seller (Q7).
- **No opt-out / `List-Unsubscribe`** for reminders (Q6). Item 15's spam gate may revisit.
- **No domain event** (`RenewalReminderSent`). Nothing listens; the mail is the use case (ADR-0030 d.5).
- **No new Compose service, no Redis run lock, no `--dry-run`.** Overlap is made safe by the claim,
  not a lock (ADR-0012 d.7: the lock was politeness).
- **No change to renew, publish, withdraw or revise**, to `ListingPublished`, to Search or to Catalog.
- **The challenge-pruning cron is not moved onto the schedule.** Its activation is deferred by owner
  decision (roadmap §Last); moving it is one line *then*, recorded in the ADR-0012 amendment.
- **No index** on `expires_at` / `renewal_reminded_for` (ADR-0031 D9; one hourly scan).
- **No retry/catch per listing.** A failure aborts the run loudly (`ponytail:` — plan D8).

## Acceptance criteria (the Definition of Done checklist)

Fixture: Ann (seller, verified, `ann@example.test`) owns **P**, published at `t` (whole seconds), so
`E = expiresAt = t + 30 d`. Bob (verified) owns **Q**. Category **Gear** is a leaf. **Clock** means
the `Clock` port: `FrozenClock` in Domain/handler tests, `MovableClock` (installed right after
`disableReboot()`/`bootKernel()`) in functional tests. "Boundary" means the instant and one second
either side.

### Domain (unit, no kernel)

- [x] **AC-1 (L-32: due window)** — `P->remindToRenew($now)` returns **false** and changes nothing at
      `E − 3 d − 1 s`; returns **true** and sets `renewalRemindedFor() == E` at `E − 3 d`; on a fresh
      P also true at `E` (live at the expiry second); false at `E + 1 s` (expired). A draft and a
      withdrawn listing (even before their stored `expiresAt`) are never due. `releaseEvents()` is
      empty after every call.
- [x] **AC-2 (L-33: once per period; a renew starts the next)** — after a true call, every later call
      in the same period returns false. Ann renews at `E − 2 d` → `E2 = now + 30 d`;
      `remindToRenew(E2 − 3 d)` is true and `renewalRemindedFor() == E2`. Withdraw + publish-again
      starts a period the same way. `publish()`, `renew()`, `withdraw()` and `revise()` never change
      `renewalRemindedFor` (asserted before/after each). `draft()` gives null.
- [x] **AC-3 (constants)** — `RENEWAL_REMINDER_DAYS === 3`; `renewalReminderDueBy($now) == $now + 3 d`
      exactly (259 200 s, UTC); `RENEWAL_REMINDER_DAYS < LIFETIME_DAYS` is asserted with a message
      naming why (a lead ≥ the lifetime would remind on publish).

### Application / persistence (real DB, DAMA)

- [x] **AC-4 (selection — the fourth copy of "live")** — `dueForRenewalReminder($now, $dueBy, $limit)`
      with `$dueBy = renewalReminderDueBy($now)` returns, ordered by `expires_at, id`:
      a published row with `expires_at = $dueBy` ✓; `$dueBy + 1 s` ✗; `expires_at = $now` ✓;
      `$now − 1 s` ✗; draft ✗; withdrawn with an in-window `expires_at` ✗;
      `renewal_reminded_for = expires_at` ✗; `renewal_reminded_for` = an *earlier* instant ✓.
      `$limit` caps the list. `countDueForRenewalReminder($now, $dueBy)` counts exactly the same rows
      (same fixture, no limit).
- [x] **AC-5 (the claim)** — `saveRenewalReminder($listing)` after `remindToRenew()`:
      returns true and changes **only** `renewal_reminded_for` (every other `listing_listing` column
      and every `listing_attribute_value` row byte-identical; no `DELETE`/`INSERT` on
      `listing_attribute_value` among the recorded statements). Returns **false** and writes nothing
      when, between load and claim, the row was renewed (`expires_at` moved), withdrawn, or already
      claimed by another run. The entity is detached afterwards (a later `flush()` issues no
      `UPDATE`).
- [x] **AC-6 (the run)** — fixture at frozen `now`: P due; Q's listing not yet due (`expires_at =
      now + 3 d + 1 s`); R due but already reminded; S expired; T draft (all with values).
      `SendRenewalRemindersHandler(limit 500)` → exactly **one** mail (Ann, about P);
      `P.renewal_reminded_for = P.expires_at`; report `reminded = 1, skipped = 0, truncated = false`;
      no statement touches `listing_attribute_value` except reads. Run again → **zero** mails
      (idempotent). Move the clock 1 s → Q's listing mailed. Ann renews P, move to its new due
      instant → P mailed again.
- [x] **AC-7 (lock and atomicity)** — a `CategoryTreeLockTest` case records that both the claim and
      the mail happen with the shared lock held. With a `RenewalReminders` double that throws:
      the run throws, `P.renewal_reminded_for` is unchanged (rolled back), and a following healthy run
      mails P.
- [x] **AC-8 (race between select and claim)** — a listing returned by the selection but renewed
      before its turn (stub the selection to return it; renew it first) is **skipped**: no mail,
      `skipped = 1`, mark unchanged.

### Mail & link

- [x] **AC-9 (the mail; privacy)** — the one mail of AC-6: `To:` exactly Ann's address; no
      `Reply-To`, `Cc` or `Bcc`; subject `Your listing “<title>” expires on <j F Y>` (UTC date of
      `E`); text **and** HTML parts contain the title, the date, *"30 days"* and the absolute URL
      `<DEFAULT_URI>/sell/drafts`; neither part contains another user's address, Bob's id, or a
      token-shaped query string. No address appears in any `app`-channel record at `warning`+ or on
      the `renewal_reminders` channel. The `SendEmailMessage` routing in `messenger.yaml` is
      unchanged (`async` outside test).
- [x] **AC-10 (the link acts only through the existing POST)** — anonymous `GET /sell/drafts` →
      302 to `/login` with `_security.main.target_path` = `/sell/drafts`; signing in (password) →
      302 to `/sell/drafts`, which shows P with its Renew form. The anonymous GET and the signed-in
      GET change no `listing_listing` row (`expires_at`, `renewal_reminded_for` unchanged).
      `GET /sell/drafts/{id}/renew` is still 405.

### The job, the schedule, the signals

- [x] **AC-11 (command)** — `muzbar:listing:remind-renewals` exits **0** and logs exactly **one**
      INFO record on channel `renewal_reminders` per run — including the all-zero run — carrying
      `reminded`, `skipped`, `truncated` (and nothing addressable: ids at most). It writes the Redis
      key `listing:renewal_reminders:last_run` = the run's `Clock` instant (ATOM) **after** the run,
      and not when the run throws. `--limit=1` with two due → `reminded = 1, truncated = true`, exit
      0; the next run mails the other. With Redis unavailable (a throwing client double) the run
      still mails, logs one `warning`, exits 0.
- [x] **AC-12 (`/health/ready`)** — the body's `jobs.renewal_reminders` is
      `{stale, last_run, age_seconds, overdue}` **in that key order** (the monitor matches
      `"renewal_reminders":{"stale":true`). No heartbeat → `stale: true`; heartbeat 10 800 s old →
      `false`; 10 801 s → `true`; garbled → `true`. `overdue` = due listings with
      `expires_at ≤ now + 3 d − 3 h` (a listing due for under 3 hours is not overdue). The status
      code is 200 with `stale: true` (body only — ADR-0012 d.7).
- [x] **AC-13 (schedule)** — the `default` schedule (from the container) holds exactly one recurring
      message, a `RunCommandMessage` for `muzbar:listing:remind-renewals`; its trigger's next run
      after `2026-12-02T10:20:00Z` is `10:23:00Z` and after `10:23:00Z` is `11:23:00Z`.
      `docker-compose.yml`'s worker command consumes `scheduler_default` **before** `async`.
      Hand-check (dev, recorded in the T10 commit): `debug:scheduler` lists it, and the worker's log
      shows a run at :23.
- [x] **AC-14 (no database clock; isolation)** — the new SQL in `DoctrineListingRepository.php` binds
      `:now`/`:due_by` and contains none of the AC-16 (listing-expiry) clock functions — the scan in
      `ListingIsolationTest` covers that file. `ListingIsolationTest` stays green: nothing under
      `Domain|Application|Infrastructure/Listing` names `identity_user` or an Identity type; the
      address is read only in `Infrastructure/Identity/Integration/RenewalRemindersForListing`.
- [x] **AC-15 (column shape)** — `listing_listing.renewal_reminded_for` is `timestamp with time zone`,
      precision 0, nullable, default null; no index or CHECK names it; after T6 `make migration.make`
      generates nothing; existing rows are null after migrating.
- [x] **AC-16 (tests bite)** — each mutation fails a named test, recorded in the T14 commit message:
      - (a) lead of 2 or 4 days: AC-3 / AC-1
      - (b) `dueBy` compared with `<`: AC-1 (`E − 3 d`) / AC-4 (`$dueBy` row)
      - (c) the live check dropped in `remindToRenew()`: AC-1 (`E + 1 s`); in the SQL: AC-4 (`$now − 1 s`)
      - (d) `expires_at > :now` in the selection: AC-4 (`expires_at = $now`)
      - (e) idempotency keyed `renewal_reminded_for IS NULL`: AC-2 / AC-6 (renewed P never mailed again)
      - (f) `remindToRenew()` doesn't record the mark: AC-2 / AC-6 (second run mails again)
      - (g) `renew()` sets `renewalRemindedFor = expiresAt`: AC-2
      - (h) the handler persists with `save()` instead of the claim: AC-6 (statements on `listing_attribute_value`)
      - (i) the claim without `expires_at = :for`: AC-5 (renewed-between case) / AC-8
      - (j) the claim without `status = 'published'`: AC-5 (withdrawn-between case)
      - (k) the mail sent before the claim, or outside `holdSteady()`: AC-7
      - (l) a `Reply-To` (any address) on the mail: AC-9
      - (m) `now()` in the selection: AC-14 scan + AC-6 (moved clock)
      - (n) the status filter missing from the selection: AC-4 (withdrawn row)
      - (o) heartbeat written before the run / on a failed run: AC-11
      - (p) the INFO line only when `reminded > 0`: AC-11 (all-zero run)
      - (q) `--limit` ignored: AC-11
      - (r) health `stale` false on a missing heartbeat, or a 503 on stale: AC-12
      - (s) the schedule's interval or command name changed: AC-13
- [x] **AC-17** — `make check` green, `make test` passes **twice in a row**, Deptrac 0 violations with
      `--fail-on-uncovered`, and the CI-mode run (`php -d zend.assertions=-1 vendor/bin/phpunit`)
      green.

---

## Failure contract

| Condition | Expected behaviour | Kind |
|---|---|---|
| Worker down (or crash-looping) at :23 | No run; nothing lost. The next run after it returns sends every reminder still due — the selection is "due and not reminded", not "due this hour". `stale` turns true after 3 h; `overdue` grows; `jobs.messenger.stale` too. A listing whose whole 3-day window passes with the worker down is never reminded (Q5) — it expires; its seller can still renew from "Your listings". | ops |
| Two runs overlap (a hand run during the scheduled one) | Both select the same ids; the claim lets exactly one mail each listing. No lock needed. | concurrency |
| The seller renews, withdraws, or a second run claims between selection and claim | Claim returns false (or `remindToRenew()` does): skipped, no mail. | race |
| The seller renews just *after* the claim commits | The mail (queued) still says the old date. Harmless: the listing is renewed; the next period gets its own reminder. | race |
| The mail port throws (missing account, DB error on enqueue) | The listing's transaction rolls back (mark not written); the run aborts with the exception → `error` → Sentry, exit ≠ 0, heartbeat not written. Next run retries it first (ordered by `expires_at`). A persistent poison row blocks later rows **loudly** (Sentry hourly, `overdue` grows) — `ponytail:` plan D8. | failure |
| Crash/SIGTERM mid-run (deploy stops the worker; no `pcntl`) | The in-flight listing's transaction rolls back (mark and queued mail together); listings already committed stay reminded; the rest go next run. | crash |
| The transport is moved off PostgreSQL one day | Enqueue no longer commits with the mark. Order is claim → mail inside the transaction, so the only new leftover is "mail sent, commit failed" → one duplicate reminder next run. Benign by construction (plan D6). | design |
| SMTP relay down | Mail waits in `messenger_messages` / `failed` as today (ADR-0010); `jobs.messenger` reports it. The mark is already committed — the reminder is not re-queued. | dependency |
| More than `--limit` due at once (item 11's backfill expires every old listing in the same second) | First run sends 500, `truncated = true`, exit 0; the next hourly runs drain the rest — well inside a 72-hour window. | volume |
| Signed-out seller clicks the link | Login (overlay page or Google), then lands on "Your listings" (ADR-0015 target path). If the session idles > 1440 s between, they land on `/account` (known ADR-0015 ceiling). | UX |
| A mail scanner prefetches the link | An anonymous GET → 302 to `/login`. Nothing changes. | security |
| Redis down during a run | Reminders still go (Postgres only); heartbeat not written, one `warning`; `stale` may turn true — a true alarm about the signal, not the job. | dependency |
| Deploy window before the migration | `listing_listing` reads select a missing column → 500s for seconds, as in every Listing migration. The worker is stopped during `migrate` (deploy.yml). | deploy |

---

## Open questions for the owner

Each has a recommended default; the plan is written to the default.

- **Q1: Symfony Scheduler or host cron?** **Recommend: Scheduler, consumed by the existing
  `messenger-worker`.** Constitution §3 names Scheduler for exactly this feature, and every reason
  ADR-0012 d.5 gave against it is now answered or does not apply: the worker *is* redeployed and
  proved running (deploy.yml, since 2026-08-02/11-29); it is not a second daemon (same worker);
  its failure is visible (`jobs.messenger`, plus this slice's heartbeat and `overdue`). The decisive
  argument for it: **the schedule ships in git and is switched on by the deploy**. The one cron line
  this repository has was never installed — for a job whose failure is "sellers silently lose their
  listings", a line outside git that nobody installs is the likeliest failure. Plan D1.
- **Q2: The renewal link — sign in and press Renew, or a token page?** **Recommend: a link to "Your
  listings"**, which already has the one-click Renew POST, behind the existing sign-in redirect.
  **Wording sign-off against PRD §6** (*"single-click renewal hyperlink"*): it becomes *"a link to
  Your listings, where Renew is one click — after signing in if you are signed out"*. A signed-in
  seller clicks exactly as often as with a token page (link, then button); only a signed-out seller
  pays one sign-in. A token page (option B, plan D3) would save that sign-in at the price of the
  repository's first unauthenticated write route and a credential in a mailbox. Revisit when alpha
  telemetry shows sellers dropping at sign-in.
- **Q3: Which context?** **Recommend: `Listing`**, and **amend Constitution §4's table**: Listing
  "gear advertisements + 30-day lifecycle, **including its renewal reminder**"; Notification "saved
  searches + **their alert mail**" (today: "saved searches + lifecycle emails"). The reminder's only
  state is a fact about one listing's current period, its selection is a predicate on Listing's own
  columns, and the reminder is the lifecycle. A Notification context created for it would need a
  port into Listing for the same predicate and its own table for a mark that is one column here.
  The §4 table says "initial map — refine as the model sharpens"; this is that. Plan D4.
- **Q4: Exactly when?** **Recommend: hourly, so the mail goes 72 to 71 hours before expiry.** Lead is
  `≤ now + 3 d`, inclusive (the I-18 / L-30 convention). Daily would land 72–48 hours before.
- **Q5: Missed windows and expired listings.** **Recommend: remind only while live.** A listing whose
  whole window passed unreminded (worker down for 3 days) gets no mail; an "it has expired" mail is a
  separate product decision. The seller can still renew from "Your listings" (renewable forever,
  ADR-0031 Q4).
- **Q6: Opt-out?** **Recommend: none.** It is a service notice about the recipient's own listing, at
  most one per listing per 30 days. Item 15's inbox tests may ask for `List-Unsubscribe`; decide then.
- **Q7: One mail per listing or a digest per seller?** **Recommend: per listing.** A digest needs
  grouping and a per-seller mark. Ceiling: a seller who published 20 listings the same hour gets 20
  mails the same hour. Revisit with Billing's business sellers (Phase 3).

Also decided in the plan, not by the owner (object if you disagree): **the mark is a column on
`listing_listing`, not a table** (D2); **claim, then mail, both inside `holdSteady()`'s transaction**
(D6); **no per-listing catch** (D8); **no Redis run lock** (D7).

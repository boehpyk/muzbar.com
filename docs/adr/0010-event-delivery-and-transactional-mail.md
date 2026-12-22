# ADR-0010: Event delivery and transactional mail — sync dispatch, async send, no outbox yet

- **Status:** Accepted
- **Date:** 2026-07-26
- **Established by** the `identity-email-verification` slice, which makes the repository's first
  listener load-bearing.
- **Amends** [ADR-0008](./0008-domain-events-recorded-on-the-aggregate.md), whose Consequences section
  names this slice as the trigger to revisit synchronous dispatch. See the dated amendment at the foot
  of that ADR.

## Context

ADR-0008 §Consequences says, verbatim: *"The moment `identity-email-verification` makes a listener
load-bearing, this must be revisited… That slice must make the choice deliberately rather than
inheriting this one."*

It does. `IssueVerificationOnUserRegistered` listens to `UserRegistered` and issues the first
verification request; if it never runs, a user registers and no mail is ever sent.

Two orthogonal questions have to be answered **together**, because answering them separately produces
an incoherent design:

1. **Event publication.** Stay with synchronous PSR-14 dispatch after `flush()` — where a crash in the
   window between commit and dispatch loses the event — or adopt a transactional outbox, or move to
   Messenger with `DispatchAfterCurrentBusStamp`.
2. **Mail delivery.** Send synchronously inside the request, where an SMTP hiccup becomes a slow or
   failed signup for an account that already exists, or asynchronously via Messenger with retries and
   a failure transport — which buys reliability and costs a worker process, a restart policy and a
   monitoring story on a one-box budget.

## Decision

**1. Event publication stays synchronous PSR-14 dispatch after a successful save. No outbox.**
ADR-0008 decisions 1–7 are unchanged; only the "must be revisited" clause is discharged.

**2. Mail is sent asynchronously through Symfony Messenger.**
`Symfony\Component\Mailer\Messenger\SendEmailMessage` is routed to an `async` transport, with a
`failed` transport for exhausted retries.

**3. The reasoning, which is the part worth keeping: the two windows are not equally bad.**

A lost **mail** is invisible and permanent — nobody finds out, and the user simply never verifies. A
lost **event** here costs the user one click on the resend form, which this slice ships anyway. That
makes the resend endpoint the honest, cheap alternative to an outbox, and it should be written down as
the decision it is rather than discovered later by someone wondering why there is no outbox. It is
also why the resend form is **anonymous** and part of *this* slice rather than a follow-up: it is the
compensating action for the accepted gap.

**4. The transport is `doctrine://default`, not Redis.** Messenger's Redis transport requires
`ext-redis`, which this image does not have (slice 1 reaches Redis through `predis/predis`). Doctrine
is durable, already installed, and costs one extra migration (`messenger_messages`). Choosing it is a
constraint being respected, not a preference.

**5. Under `APP_ENV=test`, `SendEmailMessage` is routed to `sync`** so `MailerAssertionsTrait` can
assert on mail without a worker.

**6. The operational surface is accepted explicitly:** a `messenger-worker` Compose service running
`messenger:consume async --time-limit=3600 --memory-limit=128M` with `restart: unless-stopped`. The
time limit plus the restart policy is the standard way to survive slow leaks without adding a
supervisor.

## Alternatives

- **A transactional outbox now.** The genuinely reliable option: write the event to a table in the
  same transaction as the aggregate, relay it afterwards. Rejected as premature *for the event*, given
  decision 3's asymmetry — it costs a table, a relay process and its own monitoring to close a window
  whose consequence is one extra click on a form we are shipping regardless. Revisit when an event has
  a consequence the user cannot compensate for (a payment, a search alert).
- **Messenger with `DispatchAfterCurrentBusStamp` for events.** Would require putting commands on a
  bus first, which slice 1 deliberately did not do (`RegistrationController` calls the handler
  directly). Adopting a bus to fix an event-delivery window is a large change justified by a small
  one.
- **Synchronous mail.** Simplest, and it makes the SMTP relay a hard dependency of the signup path:
  a slow relay is a slow registration and an unreachable one is a failed one — for an account that
  *already exists*, since the user is committed before the mail is attempted. Rejected.
- **Redis transport for Messenger.** Would reuse the datastore already running. Blocked on `ext-redis`
  (decision 4). Revisit only if the extension is added for another reason.
- **Fire-and-forget mail in a `kernel.terminate` listener.** Cheap asynchrony with no worker, and no
  retry, no durability and no visibility when it fails. Rejected: that is the worst of both — the
  operational invisibility of async with none of the reliability.

## Consequences

- **Easy:** registration never 500s because of mail, and never waits on SMTP. Failed sends retry and
  then land somewhere inspectable instead of vanishing. Handlers and the Domain are untouched — the
  change is `messenger.yaml`, one Compose service and one migration.
- **Hard / watched:**
  - **A stopped worker looks exactly like a healthy system** to every automated check we currently
    have. `/health/ready` probes Postgres and Redis, not queue depth. Open question deferred to
    Phase 2: teach `/health/ready` to report a stale queue. The runbook line is written now.

    **Confirmed empirically during this slice's `/verify` pass (2026-07-28), not merely predicted.**
    A trusted-proxy fix introduced a bare `%env(TRUSTED_PROXIES)%` and set the variable on the `app`
    service only; `messenger-worker` crash-looped on `EnvNotFoundException` for an entire session
    while `make check` reported all four gates green (it only `exec`s into `app`) and `/health/ready`
    returned 200. Async mail was dead the whole time and nothing said so. Two consequences worth
    carrying: **the worker's environment is a separate surface from the web container's** — every new
    required env var must be added to both, and to CI and the image build, since all four boot a
    kernel; and **`make check` is a code gate that proves nothing about whether the system runs.**
    Until `/health/ready` knows about queue depth, `docker compose ps` showing `messenger-worker`
    **running, not restarting** is part of verifying any change that touches config or the boot path.
  - **`pcntl` is absent from the PHP image, so the worker cannot shut down gracefully.**
    `messenger:consume` installs SIGTERM/SIGINT handlers only when `pcntl_signal` exists, so
    `docker compose stop` — every deploy — kills it mid-`handle()`. The message keeps its
    `delivered_at` and the Doctrine transport will not reclaim it until `redeliver_timeout`
    (default 3600s), so a verification mail can be delayed up to an hour per deploy, or double-sent
    if SMTP had already completed. The `--time-limit=3600` + `restart: unless-stopped` path is
    unaffected and correct; only the signal path is unhandled. Owed to `devops`.
  - **The failure transport is a queue nobody looks at** until someone is told to. It belongs in the
    infrastructure runbook, which is why this slice updates it.
  - **Sentry is now overdue.** The roadmap deferred it to "the first user-facing flow… when a silent
    500 starts costing a signup". That trigger fired in slice 1, and this slice adds an *asynchronous*
    failure path where a silent error is genuinely invisible. Still `devops` work, still not
    `Identity` work — and now the highest-value one outstanding.
  - **The commit→dispatch window remains open.** It is documented here as accepted, with the resend
    form as its compensating control, and `IssueVerificationOnUserRegistered` logs at error level when
    it fails so an operator sees it even before Sentry lands.

## Amendment, 2026-11-13 — the outbox trigger was met by `UserPasswordChanged`, and declined

§Alternatives says to revisit the outbox *"when an event has a consequence the user cannot compensate
for."* The `identity-password-changed-notification` slice ships the first such event: a lost
"your password was changed" notice has no resend form, no retry and no second chance. The trigger is
**met**. It was evaluated and the outbox is **still declined**; decisions 1–2 are unchanged.

1. **The loss windows are narrow and not silent.** (i) A process death between `users->save()` and
   dispatch — microseconds, in-process, no I/O between them — coincides with a visible outage.
   (ii) `send()` failing to write `messenger_messages` means Postgres went away seconds after it
   accepted the commit; the listener catches it and logs `error` with `user_id`. (iii) **The
   likeliest loss, and the one the listener never sees:** the SMTP relay refusing the message
   inside `messenger-worker`. `send()` returned long ago; after Messenger's retries the message
   lands in the `failed` transport, visible only through `messenger:failed:show`. This window is
   not narrow — it is the normal failure mode of mail — and it is what Sentry must watch.
2. **The notice is best-effort by nature.** Its own threat model concedes that an attacker who owns
   the mailbox deletes it. An outbox (table + relay process + its own monitoring, on a one-box
   budget) would buy a delivery guarantee for a signal whose value is already probabilistic.
3. **The trigger's own examples carry money or a promise** (a payment, a search alert). A security
   notice is informational. When the first event of *that* kind arrives, this clause fires again and
   the answer may differ.

What changes instead: the listener's catch is documented as having **no compensating control**
(unlike `IssueVerificationOnUserRegistered`'s resend form), so its `error` log is the only signal for
**in-request** failures (repository lookup, template render, queue write) — and that log is written
to be the Sentry alert it will become. Worker-side delivery failures (iii) never reach it; they
surface only in the `failed` transport. Both add to the Sentry carry-over.

## Note, 2026-11-13 — the Sentry carry-over was discharged by `observability-sentry`

The "Sentry is now overdue" consequence and the amendment's window (iii) are answered, not changed:
decisions 1–2 stand. Every `error` log named above — the verification listener's catch, the
password-changed listener's two logs — now reaches Sentry through one Monolog handler
([ADR-0013](./0013-error-tracking-hosted-sentry-one-capture-path.md)). Messenger's *exhausted* failures (`critical`) are reported as well, which is
what finally makes window (iii) visible; retries (`warning`) are deliberately not. **Still not
covered:** a stopped or crash-looping worker raises no error to report; that stays with the Phase 2
queue-age readiness item.

## Amendment, 2026-11-29 — the stopped worker is reported (`ops-queue-age-readiness`)

The "a stopped worker looks exactly like a healthy system" consequence, and the deferred question of
teaching `/health/ready` about the queue, are answered. Decisions 1–2 stand.

1. **`/health/ready` reports `jobs.messenger = {stale, oldest_due_age_seconds, due, failed}`, in its
   body only.** The HTTP status stays decided by Postgres and Redis — ADR-0012 decision 7's
   report-not-gate rule, applied unchanged. A stopped worker does not make the web container unable
   to serve, and the first Docker/Traefik healthcheck pointed at a gating field would restart a
   healthy web container in a loop without ever restarting the worker.
2. **"Due" is the transport's own polling predicate, and age runs from `available_at`.** A row is due
   when `queue_name = 'default' AND available_at <= now AND (delivered_at IS NULL OR delivered_at <
   now − 3600 s)` — verbatim from `doctrine-messenger`'s `Connection` (7.4.23; `redeliver_timeout`
   default, which our DSN does not set). `created_at` would make a delayed retry look late before it
   may run; excluding held rows keeps a live worker's message out, while the redeliver arm counts a
   row stranded by a killed worker (no `pcntl`) at the moment the transport would hand it out again.
   `messenger.yaml` carries a comment: a change to `queue_name`, `table_name` or `redeliver_timeout`
   there must change the probe.
3. **`stale` = oldest due age > 600 s, or the read failed.** A class constant
   (`HealthController::MESSENGER_STALE_AFTER_SECONDS`), not an env var: it has no per-environment
   value, and an env var would be a new boot-path input for nothing. 600 s outlasts every benign
   pause (the hourly `--time-limit` exit, the deploy's stop-migrate-start window) and is shorter
   than the shortest link a mail carries (password reset, 60 min). The endpoint logs nothing: a log
   line from a probe fires only when something polls it. The steady-state reader is an **external
   uptime monitor** matching the exact substring `"messenger":{"stale":true` (never a bare
   `"stale":true` — `challenge_pruning.stale` is `true` until its cron is installed).
4. **Phase 0 carry-over 4 (`messenger_messages` / `failed` growth) is closed by decision: nothing is
   pruned.** `async` rows are deleted on ack, so the table grows only when the worker stops — which
   decision 3 now reports. `failed` rows are the undelivered mail itself and the only input to
   `messenger:failed:retry`; each already reached Sentry as `critical`. A clock-based prune would
   delete undelivered mail silently, the opposite of "land somewhere inspectable". Triage is manual:
   `messenger:failed:show` → fix → `retry`, or `messenger:failed:remove <id>`.
5. **An empty queue has no age, so the deploy proves the worker stays up.** `deploy.yml` reads the
   worker's `State.Status` and `RestartCount`, waits 15 s, reads again, and fails unless both reads
   are `running` and unchanged — the boot crash loop this ADR's incident recorded. Between deploys, a
   worker that dies with an empty queue is visible only once the first mail is 10 minutes late:
   accepted.

## Amendment, 2026-12-01 — private member-to-member text rides the queue; mail called from a handler through another context's adapter

Recorded by the `seller-contact-relay` slice ([ADR-0030](./0030-seller-contact-relay-an-enquiry-in-listing-relayed-through-a-port-that-delivers.md)).

1. **The relay's message text is never stored by muzbar, but it is inside the serialized
   `SendEmailMessage`** — in `messenger_messages` until delivered, and in `failed` indefinitely
   after exhausted retries (decision 4 of the 2026-11-29 amendment: `failed` is never pruned). The
   GDPR-erasure design must reach both tables, not only the aggregates' rows.
2. **A mail can be the use case itself.** `SendEnquiryHandler`/`AnswerEnquiryHandler` call
   Listing's `Relay` port directly (no event, no listener); its adapter lives in
   `Infrastructure/Identity/Integration` and sends through the same `MailerInterface` → `async`
   path. Nothing new on the transport.

## Amendment, 2026-12-02 — an enqueue inside a writer's transaction commits with it

Recorded by the `listing-renewal-reminder` slice ([ADR-0032](./0032-renewal-reminders-on-scheduler-a-claim-then-mail-in-one-transaction.md)).

1. **The `async` transport is `doctrine://default`, the same connection as the EntityManager**, so a
   mail queued inside an open DBAL transaction is an `INSERT` into `messenger_messages` that commits
   or rolls back **with** the writer's rows. `SendRenewalRemindersHandler` relies on this: it claims a
   listing and queues its reminder inside one `holdSteady()` transaction, so in production the mark
   and the mail cannot disagree. This is not the outbox (the 2026-11-13 amendment still declines one);
   it is a property of where the queue already lives.
2. **Moving `async` off PostgreSQL** (Redis, a broker) **must re-read that call site.** The enqueue
   would then happen before the commit. ADR-0032 decision 6 orders the writes claim → mail so the
   only new leftover is one duplicate reminder, which is benign — but that is a property of that one
   call site, not of the transport, and any later handler relying on point 1 must say so at its call
   site too.
3. **Nothing changes in `test`**, where `SendEmailMessage` is `sync`: the mail is "sent" inside the
   transaction, which is exactly the off-PostgreSQL case — so the ordering is what the suite exercises.

## Amendment, 2026-12-04 — the outbox trigger met by its own named example, and declined again; a second message kind on `async`

Recorded by the `search-alert-match` slice ([ADR-0034](./0034-search-alert-matching-enqueue-only-listener-one-fragment-one-notice-derived-unsubscribe.md)).

1. **The trigger fired.** `ListingPublished` gained a listener whose consequence is a search-alert
   mail — the example this ADR named. Re-evaluated and **declined** (ADR-0034 d.2): the commit →
   enqueue window is in-process with no I/O but the enqueue; an enqueue failure is an `error` with
   both ids → Sentry; after the enqueue everything is durable; a lost notice is compensable by the
   member (the listing is on `/browse`). Re-opened by a paid alert tier.
2. **`MatchSearchAlerts` is the second message kind on `async`**, routed `sync` under `when@test`
   for the `SendEmailMessage` reason. Its handler queues mail inside a claim's transaction and relies
   on the 2026-12-02 amendment's point 1 — the call site says so.
3. **A stopped `messenger-worker` now delays alerts as well as mail**; `jobs.messenger` already
   watches the queue they share.

## Amendment, 2026-12-06 — the relay, a sending subdomain, and a waived placement gate (phase2-gate)

1. **The relay is Resend over SMTP** ([ADR-0035](./0035-transactional-mail-through-resend-over-smtp.md)),
   sending as **`no-reply@notifications.muzbar.com`**: DKIM `d=notifications.muzbar.com`, Return-Path
   `rsend.notifications.muzbar.com`, both aligned under relaxed DMARC; `_dmarc.muzbar.com`
   `p=none; sp=none; rua=` a report service (muzbar.com has no MX, so no address of its own can
   receive reports). Raise to `quarantine` after a clean month of reports — a follow-up.
2. **Until 2026-12-06 production never delivered a mail.** The box `.env` lacked `MAILER_DSN` and
   `DEFAULT_URI`, so the image's dev defaults applied: every mail went to `mailpit:1025` and into
   `failed`, and every link pointed at `http://localhost:8080`. No test could see it (a test runs in a
   simulated request; the box `.env` is hand-made). `deploy.yml` now fails unless both containers see
   `DEFAULT_URI=https://muzbar.com`, a non-dev `MAILER_DSN` and a `MAILER_FROM`.
3. **`muzbar:ops:mail-check <address>`** is the operator's proof (the `sentry-check` precedent): the
   two production mails, composed by the adapters' own `compose()`, through the real queue and relay.
4. **The placement gate was waived by the owner, not met.** One counted round: Gmail inbox; a fresh
   Yahoo inbox Spam with SPF/DKIM/DMARC passing and aligned and mail-tester 9.5/10 — reputation of a
   sending domain a few hours old, not configuration. Deliverability is judged on real mail instead
   (phase2-gate AC-22): DMARC digests, Resend bounce/complaint rates, Postmaster Tools, Yahoo Sender
   Hub, and the per-provider verification rate as the placement proxy. Microsoft (Outlook.com) was
   never tested — a known gap.

## Amendment, 2026-12-22 — erasure reaches the queue by content

Recorded by the `identity-erasure` slice ([ADR-0044](./0044-erasure-identity-orchestrates-each-context-deletes-what-it-holds-the-account-row-last.md), decision 6). `messenger_messages` rows, `failed`
included, that name an erased person's address or one of their enquiries are deleted through Identity's
`QueuedMail` port. "Never prune `failed`" stands: this is erasure, not retention. The match depends on
`PhpSerializer`'s escaped body; changing the serializer must change `DbalQueuedMail`.

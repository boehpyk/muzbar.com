# Feature Spec: ops-queue-age-readiness

> The *what & why*. Disposable — this dies once the feature ships and its behaviour lives in tests +
> code. Must not contradict the [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** ops-queue-age-readiness (Phase 2, item 9 of 15)
- **Bounded context(s):** **none** — operations. All code is `Infrastructure/Http` (the existing
  `HealthController`) plus one step in `deploy.yml`. Zero Domain, zero Application code (plan D1).
- **Related:** infrastructure.md footgun #7; roadmap Phase 0 carry-over 2 (*remainder*) and carry-over
  4; ADR-0010 §Consequences (*"a stopped worker looks exactly like a healthy system"*, open question);
  ADR-0012 (report, never gate); ADR-0013 (Sentry's blind spot: a stopped worker raises nothing).
- **Status:** Approved 2026-11-29 (Q1–Q5: all leans accepted)
- **Date:** 2026-11-29

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **due message** | A `messenger_messages` row on the `async` transport (`queue_name = 'default'`) that a worker polling **now** would take: `available_at <= now` and (`delivered_at IS NULL` or `delivered_at` older than the transport's 3600 s redeliver timeout). Exactly the transport's own polling predicate. | *pending* row (includes delayed retries not yet due, and rows a live worker is holding) |
| **oldest due age** | `now − MIN(available_at)` over due messages, in whole seconds; `null` when nothing is due. Measured from `available_at`, not `created_at`: a row cannot be late before it is allowed to run. | message age since creation |
| **stale queue** | Oldest due age **>** 600 s (`MESSENGER_STALE_AFTER_SECONDS`). Means "no worker has taken a runnable message for 10 minutes" — i.e. the worker is stopped, crash-looping, or wedged. | a non-empty `failed` transport (a delivery problem, not a stopped worker) |
| **failed count** | Rows with `queue_name = 'failed'` — exhausted retries, i.e. undelivered mail awaiting an operator. | `due` |
| **reported, not gated** | A field in `/health/ready`'s body that never changes its status code (ADR-0012's rule). | a readiness check in `checks` |

## User story

As **the operator** (one person, no pager), I want `/health/ready` to say when no worker has drained
the mail queue for ten minutes, and how many messages have failed, so that **a stopped
`messenger-worker` stops looking exactly like a healthy system** — before Phase 2 triples the kinds of
mail that depend on it.

## In scope

- `/health/ready` body gains `jobs.messenger` with exactly four fields, in this order:
  `stale` (bool), `oldest_due_age_seconds` (int|null), `due` (int|null), `failed` (int|null).
- One SQL statement against `messenger_messages` per readiness request; no new index, no migration.
- **Reported, never gated:** the HTTP status stays decided by Postgres + Redis only.
- `deploy.yml`: after the worker is started on the new image, fail the deploy if it is not
  **running** or its `RestartCount` grows over 15 s (the crash-loop case an empty queue cannot show).
- **Decision on carry-over 4** (growth of `messenger_messages` / `failed`): no pruning job (plan D7),
  recorded in ADR-0010's amendment and the runbook; carry-over 4 closed.
- Docs: ADR-0010 amendment, infrastructure.md (footgun #7, *Health checks*, the queue runbook incl.
  `failed` triage and the external monitor), roadmap, `docker-compose.yml` comment,
  `HealthController` docblock, CLAUDE.md status, FORboehpyk.md.

## Non-goals (explicit — hold the line)

- **No 503 for a stale queue or a non-empty `failed`.** Same argument as ADR-0012 (plan D3).
- **No Domain/Application code, no port, no value object, no event** (plan D1).
- **No pruning of `failed` and no retention policy for it** (plan D7). No Messenger table becomes
  Identity's pruning command's business (carry-over 4's own warning).
- **No logging/Sentry event from the readiness endpoint** (plan D5). Exhausted failures already reach
  Sentry as `critical` (ADR-0013).
- **No in-repo alerting/poller** (no cron, no scheduler, no Sentry Crons). Who *reads* the field in
  steady state is the external monitor the owner configures (Q1) — documented, not built.
- **No `pcntl`** / graceful worker shutdown (ADR-0010's other watched item; separate `devops` work).
- No env var / config parameter for the threshold (plan D4).
- No queue-depth threshold (`due` is reported, not judged): depth without age cannot tell a burst
  from a stall.

## Acceptance criteria (the Definition of Done checklist)

Tests: `MessengerQueueHealthTest` (functional, DAMA, `MovableClock` swapped in as
`ChallengePruningHealthTest` does). Rows are written **through the real `messenger.transport.async`
and `messenger.transport.failed` services**, never raw SQL, so the table and queue names are pinned
to `messenger.yaml`, not to a copy of them.

- [ ] **AC-1 (shape)** — `jobs.messenger` exists and has exactly the keys `stale`,
      `oldest_due_age_seconds`, `due`, `failed`, in that order, with no extra key. `jobs.challenge_pruning`
      is unchanged.
- [ ] **AC-2 (empty)** — empty table: `stale: false`, `oldest_due_age_seconds: null`, `due: 0`,
      `failed: 0`; status 200.
- [ ] **AC-3 (fresh mail is not stale)** — one message sent on `async`, clock at its `available_at`
      + 60 s: `due: 1`, `oldest_due_age_seconds: 60`, `stale: false`.
- [ ] **AC-4 (boundary)** — clock at `available_at` + 600 s → `stale: false`; + 601 s → `stale: true`
      (strictly greater). The test reads `available_at` back from the row first: the transport rounds a
      sub-second instant **up** to the next second.
- [ ] **AC-5 (stale never gates)** — with `stale: true` **and** `failed ≥ 1`, the status is **200** and
      `status` is `ready`.
- [ ] **AC-6 (oldest wins)** — two due messages, `available_at` 700 s and 30 s ago: age 700,
      `due: 2`, `stale: true`.
- [ ] **AC-7 (delayed retry is not due)** — a message sent with a `DelayStamp` of 20 min; clock
      + 15 min → `due: 0`, age `null`, `stale: false`; clock + 25 min → age 300 (from `available_at`,
      not `created_at`), `stale: false`.
- [ ] **AC-8 (held by a live worker is not due)** — a message claimed through the transport's `get()`
      (sets `delivered_at`, as a running worker does); clock at `available_at` + 700 s and
      `delivered_at` + < 3600 s → `due: 0`, `stale: false`.
- [ ] **AC-9 (stranded past redeliver is due)** — the same claimed message with the clock past
      `delivered_at` + 3600 s → `due: 1`, `stale: true` (a worker killed mid-handle and never back).
- [ ] **AC-10 (failed is counted and is not due)** — one message sent on `failed`, clock + 1 h:
      `failed: 1`, `due: 0`, `stale: false`.
- [ ] **AC-11 (keyword contract)** — the raw body contains the exact substring
      `"messenger":{"stale":true` when stale and `"messenger":{"stale":false` when not — the string the
      external monitor matches (Q1). Field order is therefore part of the contract.
- [ ] **AC-12 (timezone)** — with `date_default_timezone_set('America/New_York')` for the request,
      AC-3's age is still exactly 60 (columns are UTC wall time; the read parses them as UTC).
- [ ] **AC-13 (unreadable never 500s)** — with `messenger_messages` renamed inside the test's
      transaction (DDL is transactional; DAMA rolls it back): status 200 (Postgres still answers
      `SELECT 1`), `jobs.messenger` = `{stale: true, oldest_due_age_seconds: null, due: null,
      failed: null}`. "Could not read" is reported as stale, never as healthy.
- [ ] **AC-14 (one statement)** — the section issues exactly one statement against
      `messenger_messages` (`QueryRecordingStatement`).
- [ ] **AC-15 (deploy catches a crash loop)** — `deploy.yml` fails with an `::error::` naming
      `messenger-worker` when the worker is not `running` or its `RestartCount` grew across 15 s after
      `up -d`. Hand-checked once in the dev stack with a worker `command:` that exits 1 (the snippet
      fails) and once with the real command (it passes); both outputs pasted into the PR.
- [ ] **AC-16 (zero inside code)** — the diff touches nothing under `src/src/Domain` or
      `src/src/Application`; no new env var; no migration (`make migration.make` empty).
- [ ] **AC-17 (docs)** — ADR-0010 amendment (open question answered; carry-over 4 decision);
      infrastructure.md footgun #7 row, *Health checks*, and the queue runbook rewritten around
      `jq .jobs.messenger` + `failed` triage + the monitor; roadmap item 9 ticked, carry-over 2
      remainder and carry-over 4 marked closed; `docker-compose.yml` worker comment and
      `HealthController`'s "WHAT THIS DELIBERATELY DOES NOT DO" paragraph no longer call it open;
      CLAUDE.md status; FORboehpyk.md.
- [ ] **AC-18 (tests bite)** — each mutation fails a named test (recorded in the commit message):
  - (a) drop `available_at <= :now` from the due predicate → AC-7
  - (b) age from `MIN(created_at)` → AC-7 (second half)
  - (c) drop the `delivered_at` clause (count held rows) → AC-8
  - (d) `delivered_at IS NULL` only (no redeliver arm) → AC-9
  - (e) drop `queue_name = 'default'` from the due predicate → AC-10
  - (f) count `failed` on the wrong queue name → AC-10
  - (g) `>=` instead of `>` → AC-4
  - (h) let `stale` set the status to 503 → AC-5
  - (i) remove the section's `try/catch` → AC-13
  - (j) parse `MIN(available_at)` in the default timezone → AC-12
  - (k) move `stale` after another key → AC-11
  - (l) initialise `stale` to `false` → AC-13
  - (m) `MIN` → `MAX` → AC-6

## Failure contract

| Condition | Expected behaviour |
|---|---|
| Worker stopped / crash-looping, mail queued | After 10 min: `jobs.messenger.stale: true`, status still 200. The external monitor (Q1) alerts. |
| Worker stopped, queue empty | `stale: false` — nothing is late yet. The first queued mail flips it 10 min later. A deploy-time crash loop is caught by AC-15 instead. |
| Worker killed mid-handle (no `pcntl`, every deploy) | Row held; not due until 3600 s after `delivered_at` (transport's own rule). Then due; a live worker takes it within a poll, so `stale` can flicker `true` for ~1 s once. Accepted. |
| Delivery failing (SMTP refuses) | Retries are delayed rows (not due); exhaustion moves the row to `failed` → `failed` grows, `stale` stays false; Sentry already has a `critical` (ADR-0013). Runbook: `messenger:failed:show` → fix → `retry` or `remove`. |
| `messenger_messages` unreadable | Section `{stale: true, nulls}`; status from `checks` only; never 500. |
| Postgres down | `checks.postgres.ok: false` → 503 (unchanged); section as above. |
| Clocks disagree (DB vs PHP) | N/A — `available_at` is written by PHP (`new DateTimeImmutable('UTC')`) and read against `Clock`, both PHP. |

## Open questions for the owner

- **Q1 — who reads `stale` in steady state?** Nothing polls `/health/ready` today except the deploy
  smoke check (no Docker/Traefik healthcheck points at it; infrastructure.md lists an uptime ping as
  planned). **Lean:** a free external uptime monitor (owner's account, outside the repo) on
  `https://muzbar.com/health/ready`, alerting on non-200 **or** body containing
  `"messenger":{"stale":true` (AC-11 pins that string). Without it, the field is visible but nobody is
  told — the slice removes the blindness only for whoever looks. Alternatives: log `error` from the
  endpoint when stale (→ Sentry; fires only when something polls, once per poll — rejected, D5); a
  separate `/health/queue` that 503s (a second endpoint for the same fact — rejected unless the chosen
  monitor cannot match keywords).
- **Q2 — threshold 600 s?** Longest benign pause is the deploy's stopped-worker window (migrate +
  cache:clear, < 2 min); a reset link lives 60 min, so mail 10 min late is already a user-visible
  failure. Lean: 600.
- **Q3 — the deploy crash-loop check (AC-15) in this slice?** It is the only thing that catches the
  incident ADR-0010 actually recorded (worker crash-looping on `EnvNotFoundException`) at the deploy
  that causes it, with an empty queue. ~8 lines of YAML. Lean: in.
- **Q4 — carry-over 4: no automatic pruning of `failed`?** `async` cannot grow while a worker runs
  (ack/reject DELETE the row); `failed` rows *are* the undelivered mail and the only input to
  `messenger:failed:retry`. Lean: never auto-prune; the `failed` count is the growth signal.
- **Q5 — ADR shape:** lean an **ADR-0010 amendment** (it answers ADR-0010's own open question by
  applying ADR-0012's existing report-not-gate rule) rather than ADR-0030.

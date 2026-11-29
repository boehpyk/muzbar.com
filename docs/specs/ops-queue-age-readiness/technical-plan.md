# Technical Plan: ops-queue-age-readiness

> The *how*. Disposable. Approved with the feature-spec before any code.

## Decisions

**D1 — No bounded context, no Domain, no Application code.** CLAUDE.md's rule is *put in the Domain
the part that can be wrong*. The part that can be wrong here is "which rows is a worker failing to
take?" — and that is **Messenger's** polling predicate over **Messenger's** table, not a business rule.
Contrast ADR-0012: the pruning thresholds were the challenge aggregates' own retention policy, so they
stayed on the aggregates and `/health/ready` reached them through Identity's ports. Here there is no
aggregate whose policy it is. A port would be an interface with one implementation and no inside
caller (the `identity-password-changed-notification` precedent: a port exists so the inside can reach
the outside; nothing inside asks about the mail queue). The proof that the predicate is right is
therefore not a Domain unit test but AC-3…AC-10, which write rows **through the real transports**.

**D2 — The predicate mirrors the transport's, verbatim.** Checked in
`vendor/symfony/doctrine-messenger/Transport/Connection.php` (Messenger 7.4.23):
- `send()` writes `available_at = now(UTC) + delay` (rounded **up** to the second) and
  `created_at = now(UTC)`; a retry is a **new** row with a `DelayStamp`, the old one acked.
- the worker takes `queue_name = ? AND available_at <= now AND (delivered_at IS NULL OR
  delivered_at < now − redeliver_timeout)`; `redeliver_timeout` defaults to **3600** and our DSN does
  not set it.
- `ack()` and `reject()` **DELETE** the row.

So **due** = that predicate on `queue_name = 'default'`, and age is measured from `available_at`:
- `created_at` would make a delayed retry look late before it is allowed to run (AC-7);
- excluding `delivered_at` rows keeps a live worker's in-hand message out (AC-8), while the redeliver
  arm keeps a row stranded by a killed worker (no `pcntl`, ADR-0010) in (AC-9) — the same moment the
  transport itself would hand it out again.

**D3 — Reported, never gated (ADR-0012's rule, applied).** Readiness answers "should traffic come to
this instance?" A stopped worker does not make the web container unable to serve. Today the only
status-code consumer is `deploy.yml`'s `curl -f` smoke check (no Docker or Traefik healthcheck
targets `/health/ready` — verified in `docker-compose.yml`), so a 503 would *currently* only fail
deploys; but the endpoint's documented contract is the Docker/Traefik one, and the first healthcheck
added later would turn a stalled mail queue into a restart loop of a healthy web container — which
does not restart the worker. Body only.

**D4 — Threshold is a class constant, not config:** `HealthController::MESSENGER_STALE_AFTER_SECONDS
= 600`, docblocked like `PRUNING_STALE_AFTER_SECONDS`. It has no per-environment value (tests drive
ages with `FrozenClock`, not with a knob), so an env var would be config for a value that never
changes — and a new boot-path input (the `%env()%` footgun) for nothing. Why 600: longer than every
benign pause — the hourly `--time-limit` exit (seconds), the deploy's stop-migrate-start window
(< 2 min), retry delays (1/2/4 s, and not due anyway) — and shorter than the shortest link that mail
carries (password reset: 60 min). Strictly `>`.

**D5 — No logging, no Sentry from the endpoint.** A log line from a readiness probe fires only when
something polls it, and then once per poll (Sentry quota) — it moves the "who polls?" question
without answering it. Exhausted deliveries are already `critical` → Sentry (ADR-0013 note in
ADR-0010). The steady-state reader is an external monitor (Q1); AC-11 pins the substring it matches.

**D6 — One statement, no index, no migration.** `async` rows are deleted on ack, so the table holds
only due/held/delayed rows plus `failed` — tens of rows in a healthy system. One aggregate statement
with `FILTER` clauses reads it once; the existing `(queue_name, available_at, delivered_at, id)` index
would serve a `MIN` alone, but a seq scan of a near-empty table is cheaper than a second statement.
Revisit only if `failed` reaches thousands (it cannot silently: AC-10's count is the signal).

**D7 — Carry-over 4: no pruning, closed by decision.** `messenger_messages` on `async` cannot grow
without bound while a worker runs (D2: ack deletes); when it grows, that **is** the stopped worker this
slice reports. `failed` grows only by exhausted deliveries, each already a Sentry `critical`; its rows
are the undelivered mail itself and the only input `messenger:failed:retry` has. A clock-based prune
would delete undelivered mail silently — the opposite of ADR-0010's "land somewhere inspectable".
Triage is manual: `messenger:failed:show` → fix → `retry`, or `messenger:failed:remove <id>` for
mail that should never go. The pruning command stays Identity's and is not extended (carry-over 4's
own warning).

**D8 — Deploy-time crash-loop check (Q3).** An empty queue has no age, so a worker that crash-loops
on boot (the incident ADR-0010 recorded) is invisible until the first mail is 10 min late. The deploy
already proves the worker runs the right *image*; it now also proves it *stays up*: read
`{{.State.Status}} {{.RestartCount}}` of the worker container, sleep 15 s, read again; fail unless
both reads are `running` and the count did not change. Docker's restart backoff starts at 100 ms and a
boot crash takes ~1 s, so a crash loop restarts several times in 15 s.

## Domain layer (pure PHP)

**None** (D1). No aggregate, value object, event or port; nothing under `src/src/Domain` changes.

## Application layer

**None** (D1). No command, query or handler.

## Infrastructure layer

- **HTTP:** `src/src/Infrastructure/Http/Controller/HealthController.php`
  - `ready()` adds `'messenger' => $this->messengerStatus($db, $clock)` to `jobs`, **after**
    `challenge_pruning`; `$ready` is still computed from `$checks` before either (D3).
  - New constant `MESSENGER_STALE_AFTER_SECONDS = 600` (D4), and a private
    `messengerStatus(Connection $db, Clock $clock): array` mirroring `challengePruningStatus()`'s
    shape: starts at `['stale' => true, 'oldest_due_age_seconds' => null, 'due' => null,
    'failed' => null]` and is only argued down; one `try { … } catch (\Throwable) {}` around the read.
  - Statement (D2, D6), parameters as `Y-m-d H:i:s` strings of `Clock::now()` in UTC and that minus
    3600 s:
    ```sql
    SELECT MIN(available_at) FILTER (WHERE <due>) AS oldest_due,
           COUNT(*)          FILTER (WHERE <due>) AS due,
           COUNT(*)          FILTER (WHERE queue_name = 'failed') AS failed
      FROM messenger_messages
    -- <due> = queue_name = 'default' AND available_at <= :now
    --         AND (delivered_at IS NULL OR delivered_at < :redeliver_before)
    ```
  - `oldest_due` is parsed with `new \DateTimeZone('UTC')` explicitly (AC-12); age =
    `now − oldest_due` in seconds (never negative: a due row has `available_at <= now`, so no clamp).
  - The literals `'default'`, `'failed'`, `messenger_messages`, `3600` each get a one-line comment
    naming their source (`messenger.yaml` DSN defaults / the transport's `redeliver_timeout`
    default). The test writes through the real transports, so the first three are pinned; the fourth
    is pinned by behaviour (AC-9) against the default.
  - Rewrite the docblock paragraph "WHAT THIS DELIBERATELY DOES NOT DO" (it calls the queue question
    open) to point at `messengerStatus()`.
- **Config:** `src/config/packages/messenger.yaml` — one comment beside `async`/`failed`: *changing
  `queue_name`, `table_name` or `redeliver_timeout` here must change `HealthController::
  messengerStatus()`'s predicate too.* No value changes.
- **Deploy:** `.github/workflows/deploy.yml`, *Release over SSH* script, after the image loop (D8):
  ```sh
  cid="$(docker compose ps -q messenger-worker)"
  before="$(docker inspect -f '{{.State.Status}} {{.RestartCount}}' "$cid")"
  sleep 15
  after="$(docker inspect -f '{{.State.Status}} {{.RestartCount}}' "$cid")"
  if [ "${before%% *}" != running ] || [ "$before" != "$after" ]; then
    echo "::error::messenger-worker is not staying up ($before -> $after). docker compose logs messenger-worker"
    exit 1
  fi
  ```
  Also correct the adjacent comment *"Messenger handles SIGTERM by finishing the message in flight"*
  — false without `pcntl` (ADR-0010); say the row is held until `redeliver_timeout`.
- **Compose:** `docker-compose.yml` worker comment: the watched consequence is now answered
  (`jobs.messenger.stale` + the deploy check); no service change.
- **Async / external / DI:** none. `Connection` and `Clock` are already injected into `ready()`.

## Interface boundary & input contract

`GET /health/ready` — no input. Response body gains, under `jobs` (after `challenge_pruning`):

```json
"messenger": {"stale": false, "oldest_due_age_seconds": null, "due": 0, "failed": 0}
```

- Key order is contract (AC-11): `json_encode` emits PHP array order without spaces, so the monitor
  matches `"messenger":{"stale":true`.
- `stale`: bool, `true` iff oldest due age > 600 **or** the read failed.
- `oldest_due_age_seconds`: int ≥ 0 or `null` (nothing due / unreadable).
- `due`, `failed`: int ≥ 0 or `null` (unreadable).
- Status code and `status`/`checks`: unchanged semantics.

## Data & migrations

None. No new table, column or index (D6). `make migration.make` stays empty (AC-16).

## Test plan

- **Domain unit:** none — no Domain code (D1).
- **Functional:** `src/tests/Functional/Http/MessengerQueueHealthTest.php` (WebTestCase, DAMA):
  - fetch `messenger.transport.async` / `messenger.transport.failed` from the test container and
    `send(new Envelope(new \stdClass()))` (with `DelayStamp` for AC-7); claim with `get()` for AC-8/9.
    Under DAMA the inserts roll back; `when@test` routes `SendEmailMessage` to `sync` but the
    transports themselves exist and write to `muzbar_test`.
  - read `available_at`/`delivered_at` back with DBAL, then swap `SystemClock` for a `FrozenClock` at
    the instant under test (`ChallengePruningHealthTest`'s seam: `getContainer()->set(SystemClock::
    class, …)` + `disableReboot()`).
  - AC-12 sets and restores `date_default_timezone_set()` in `try/finally`.
  - AC-13 runs `ALTER TABLE messenger_messages RENAME TO messenger_messages_gone` first (DDL is
    transactional; DAMA rolls it back) and is the test's last database action.
  - AC-14 via `QueryRecordingStatement` (as `PublicListingTest`): exactly one recorded statement
    names `messenger_messages`.
  - `ChallengePruningHealthTest`'s exhaustive-shape test still passes (only `jobs` gains a sibling).
- **Mutations:** AC-18 (a)–(m), each run and recorded in the commit message.
- **Hand-check:** AC-15 in the dev stack (one failing, one passing run of the snippet); after deploy,
  `curl -s https://muzbar.com/health/ready | jq .jobs.messenger` on the box, then
  `docker compose stop messenger-worker`, register a test account, wait 10 min, see `stale: true`,
  start the worker, see it drain. Logged in infrastructure.md.

## ADR

**Recommend a dated ADR-0010 amendment**, not a new ADR: it answers ADR-0010's own deferred question
("teach `/health/ready` to report a stale queue") by applying ADR-0012's existing report-not-gate
rule, and records D2 (age from `available_at`, the transport's predicate), D4, D7 (carry-over 4: never
auto-prune `failed`) and D8. ADR-0012 gets a one-line cross-reference (its "stays open and separate"
paragraph is now answered). Escalate to ADR-0030 only if the owner picks the separate-endpoint
alternative in Q1.

## Risks / open questions

1. **Steady-state reader (Q1).** Without an external monitor the field is accurate and unread. This is
   the slice's real ceiling; documented in the runbook, not built.
2. **Coupling to Messenger internals (D2).** A Messenger upgrade that changes the polling predicate,
   or a DSN that sets `queue_name`/`redeliver_timeout`, silently diverges the probe. AC-3…AC-10 write
   through the real transport, so a predicate or naming change in Messenger fails them; a DSN option
   is guarded by the `messenger.yaml` comment only.
3. **Empty queue hides a dead worker** until the first mail is 10 min late — accepted; D8 covers the
   deploy-time case, which is the one that has actually happened.
4. **AC-13's rename** aborts the DAMA transaction for the rest of that test — keep it last and alone.
5. `jobs.challenge_pruning.stale` is permanently `true` until the pruning cron is installed (roadmap
   deferred activations) — which is exactly why the monitor must match the `messenger`-prefixed
   substring and not `"stale":true`.

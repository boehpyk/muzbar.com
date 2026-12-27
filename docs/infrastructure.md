# Muzbar Infrastructure Plan

Target: **one existing VDS**, Docker Compose, sharing the box (and the Traefik proxy) with
samolit.com. Decisions in [ADR-0003](./adr/0003-infra-single-vds-compose-traefik.md). This doc is the
operational blueprint + the footgun checklist that turns the owner's hard-won war stories into guard
rails.

## Topology

```
                      Internet :443
                          │
                   ┌──────▼───────┐   (shared, external docker network: `traefik`)
                   │   Traefik    │   Let's Encrypt (certresolver=le)
                   │  (existing)  │   --providers.docker.network=traefik   ← pinned!
                   └──────┬───────┘
                muzbar.com│         ┌ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ┐
                  ┌────▼───┐          existing shared Umami instance (own
                  │ nginx  │        │ compose stack; muzbar sends tracking  │
                  └───┬────┘          events to it — NOT part of this stack)
                      │ fastcgi     └ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ─ ┘
                 ┌────▼─────┐
                 │   app    │             default network (internal only — NO published ports in prod)
                 │ PHP-FPM  │
                 └─┬───┬──┬─┘
        ┌──────────┘   │  └───────────┐
   ┌────▼────┐   ┌─────▼────┐   ┌─────▼────┐   ┌──────────┐   ┌───────────┐
   │postgres │   │  redis   │   │  worker  │   │scheduler │   │  (mailpit │
   │ :16     │   │  :7      │   │messenger │   │Scheduler │   │  dev only)│
   └─────────┘   └──────────┘   └──────────┘   └──────────┘   └───────────┘
```

- **The `worker` box is real as of 2026-07-28** (`messenger-worker`, added by
  `identity-email-verification`); the `scheduler` box is still a plan. The worker runs the same image
  as `app` with a different command, publishes no ports and mounts no assets volume — see
  *Outgoing mail & the queue* below, and note footgun #7: **nothing currently alerts when it stops.**
- **Analytics is not in this stack.** muzbar reuses the Umami container already running on the VDS
  (its own compose stack); the public layout just embeds muzbar's tracking snippet. Nothing to deploy.
- **Prod ports:** only `nginx` joins the `traefik` network. **Postgres, Redis, app expose no host
  ports.** They talk over the internal `default` network by service name.
- **Dev ports:** `docker-compose.dev.yml` binds `postgres`, `mailpit`, `nginx` to `127.0.0.1` only —
  reachable from the host / over SSH, never from the internet.

## Compose file strategy (from samolit, proven)

- `docker-compose.yml` — production. `build target: production`, Traefik labels, healthchecks,
  `restart: unless-stopped`, **no datastore `ports:`**.
- `docker-compose.dev.yml` — **explicitly passed, never auto-loaded** (`-f docker-compose.yml -f
  docker-compose.dev.yml`). Switches to `development` target, live-mounts source, adds Xdebug +
  Mailpit, binds ports to `127.0.0.1`. Not auto-loading it is the safety mechanism that prevents
  running dev config (open ports, debug) on prod.

## The footgun checklist (design against these — they have all bitten before)

| # | Failure | Symptom | Guard |
|---|---|---|---|
| 1 | Traefik picks wrong Docker network IP | TLS ok, then silence, **504 at exactly 30 s**, no logs | Pin `--providers.docker.network=traefik`; keep nginx on both `default` + `traefik` |
| 2 | Docker bypasses UFW (writes iptables directly) | a `ports:` mapping is a public hole even with UFW "deny" | No datastore ports in prod; admin/data bind `127.0.0.1`; reach via SSH tunnel |
| 3 | Stale **anonymous** Postgres volume | password auth fails after changing `POSTGRES_PASSWORD` | **Named volumes only** (`postgres_data:`); note `down -v` won't drop anonymous volumes |
| 4 | Bare `redis` hostname resolves to redis.com | intermittent cache failures / wrong host | Redis **password** + explicit Docker **network alias** |
| 5 | Health check returns 200 because PHP runs | outages hidden behind a green check | Separate **liveness** (process up) from **readiness** (probe Postgres + Redis) |
| 6 | PHP-FPM `max_children` / Doctrine hydration OOM | worker/app OOM under load on the shared box | Cap FPM children; partial hydration / batching in Doctrine; `--memory` on Messenger consume |
| 7 | **Messenger worker stopped** (crashed, never restarted, wrong transport name) | mail simply never arrives; **every automated check stays green**, because `/health/ready` probes Postgres and Redis, not queue depth | `restart: unless-stopped` + `--time-limit=3600`; **answered 2026-11-29** (`ops-queue-age-readiness`): `/health/ready`'s `jobs.messenger.stale` (oldest due mail > 10 min, body only — never the status code) read by an external monitor, plus a deploy check that the worker stays up. Runbook below |
| 8 | Two dev containers sharing one live-mounted `var/cache/` | `require(var/cache/dev/ContainerXXXX/getSomeService.php): Failed to open stream` — a 500 on **every** route including the error page, from correct code with a green test suite | `docker-compose.dev.yml` gives `messenger-worker` an anonymous volume over `var/cache`. Prod is unaffected: no bind mount, so each container has its own `var/` |
| 9 | `SENTRY_RELEASE` added to the box `.env` | every release reports as the same value, so Sentry cannot tell a regression from a still-open old bug — and nothing fails | `env_file:` outranks the image's `ENV`, so the baked git SHA is silently overridden. The release is **baked at build** (`ARG`/`ENV SENTRY_RELEASE`); never put it in `.env` or `.env.example` |

A **pre-commit hook** greps compose files for public `ports:` on `postgres`/`redis` and for a missing
Traefik network pin, and blocks the commit (see [tooling.md](./tooling.md)).

## Health checks

- `GET /health/live` → process is up (no dependency calls). For Docker/Traefik liveness.
- `GET /health/ready` → actively probes Postgres (`SELECT 1`) and Redis (`PING`); returns per-check
  status and a non-200 if any dependency is down. Never a bare `return 'ok'`.
- **Its body also reports background work, and that part never changes the status code:**
  `jobs.challenge_pruning` (ADR-0012), `jobs.messenger` (ADR-0010, 2026-11-29 amendment) and
  `jobs.renewal_reminders` (ADR-0032; see *Listing: renewal reminders*). A
  stopped worker or a stalled pruner is not a reason to stop serving traffic, and a 503 over one
  would make the first Docker/Traefik healthcheck restart a healthy web container in a loop.
- **The mail worker is now visible — but only to something that reads the body.** A worker that
  stopped leaves the status at 200 and sets `jobs.messenger.stale: true` once the oldest waiting mail
  is more than 10 minutes overdue. **With an empty queue there is no age**, so a dead worker shows
  only after the next mail is 10 minutes late; the deploy covers the boot-crash case separately.

## Outgoing mail & the queue (runbook)

Mail is asynchronous ([ADR-0010](./adr/0010-event-delivery-and-transactional-mail.md)): the app
writes a `SendEmailMessage` into `messenger_messages` on `doctrine://default` and the
**`messenger-worker`** service drains it. Nothing is delivered while that container is down.

```bash
curl -s localhost:8080/health/ready | jq .jobs.messenger  # the signal to trust (see below)
docker compose ps messenger-worker                        # is it even up?
docker compose logs messenger-worker --tail=50            # it exits hourly by design (--time-limit)
make console cmd="messenger:failed:show"                  # exhausted retries land here
make console cmd="messenger:failed:retry"                 # after fixing the cause
# queue depth — a number that only ever grows means the worker is not consuming
docker compose exec -T postgres psql -U "$DB_USERNAME" -d "$DB_DATABASE" \
  -c "select queue_name, count(*) from messenger_messages group by queue_name;"
```

### Reading `jobs.messenger`

```json
"messenger": {"stale": false, "oldest_due_age_seconds": null, "due": 0, "failed": 0}
```

- **`due`** — mails a worker should have taken: on the `default` queue, `available_at` passed, and not
  held by a live worker (a row held for > 3600 s counts again — a worker killed mid-send strands it,
  and that is when the transport hands it out again). A delayed retry is **not** due until its
  delay has passed. In a healthy system: 0, or a few for a second.
- **`oldest_due_age_seconds`** — seconds since the oldest due mail became available (from
  `available_at`, never `created_at`). `null` when nothing is due.
- **`stale`** — `true` when that age is **> 600 s**, *or* when the table could not be read (then the
  three numbers are `null`). **Act on it**: `docker compose ps messenger-worker`, its logs, restart it.
- **`failed`** — mails that exhausted their retries. Each already reached Sentry as `critical`.
  **Not part of `stale`, and never pruned** (ADR-0010 amendment, 2026-11-29): a `failed` row *is* the
  undelivered mail and the only input `retry` has. Triage by hand:
  ```bash
  make console cmd="messenger:failed:show"            # what and why
  # fix the cause (relay, template, config), then
  make console cmd="messenger:failed:retry"           # or retry <id>
  make console cmd="messenger:failed:remove <id>"     # mail that should never go (e.g. long expired link)
  ```
  A `failed` that only grows is a Sentry alert nobody acted on, not a database problem.

### The external monitor (owner, once)

Nothing in the stack polls `/health/ready`, so `stale` is accurate and unread until something does.
Point a free external uptime monitor (keyword type) at `https://muzbar.com/health/ready` and alert
when the body **contains** exactly:

```
"messenger":{"stale":true
```

**Never a bare `"stale":true`** — `jobs.challenge_pruning.stale` is `true` until the pruning cron is
installed, so it would alert permanently. The key order is pinned by `MessengerQueueHealthTest`; keep
the monitor's ordinary non-200 alert on too (Postgres/Redis). A 5-minute check interval is plenty.
A **second** keyword monitor, `"renewal_reminders":{"stale":true`, watches the Scheduler's hourly
run — see *Listing: renewal reminders*.

### The deploy proves the worker stays up

After `up -d`, `deploy.yml` reads the worker's `State.Status` + `RestartCount`, waits 15 s, reads
again, and fails unless both read `running` with the same count — the boot crash loop
(`EnvNotFoundException`, ADR-0010) that an empty queue would hide. On failure:
`docker compose logs messenger-worker`.

### Post-deploy hand-check (once, after the first deploy of `ops-queue-age-readiness`)

```bash
curl -s https://muzbar.com/health/ready | jq .jobs.messenger   # expect stale:false, due:0
docker compose stop messenger-worker      # hand-run compose needs MUZBAR_IMAGE (memory note)
# register a throwaway account (or request a password reset), wait > 10 minutes
curl -s https://muzbar.com/health/ready | jq .jobs.messenger   # expect stale:true, due ≥ 1, HTTP 200
docker compose up -d messenger-worker     # watch it drain back to stale:false, due:0
```

| Date | stale:false before | stale:true while stopped | drained after | monitor alerted |
|---|---|---|---|---|
| — | | | | |

### Three things to know before debugging

- ✅ **`deploy.yml` used to never restart `messenger-worker` — fixed 2026-08-02.** For four releases
  the deploy did `docker compose pull app` and `docker compose up -d app nginx`, with the worker in
  neither list, so it served code from some earlier deploy indefinitely and the only symptom was
  behaviour that did not match the source. It now pulls both services, **stops the worker for the
  migration window** (it is the one process that keeps executing application code while `migrate`
  runs), starts it last on the new image, and **fails the deploy** if either container is not on the
  image just released — because the reason this survived four releases is that a stale worker is
  invisible from the outside.
  **Why it was urgent rather than tidy:** Twig mail templates are rendered by `BodyRenderer` at *send*
  time, and sending happens in the worker. A stale worker therefore cannot render a mail template
  added by the deploy that just ran — the message fails into a transport nobody reads, which is
  indistinguishable from no mail having been requested.
  **If you are reading this while debugging missing mail from before 2026-08-02**, the worker may
  still be on an old image: check `docker compose images messenger-worker` against
  `docker compose exec -T messenger-worker ls templates/email/`, and drain anything stranded with
  `make console cmd="messenger:failed:show"`. The manual recovery is unchanged:
  `docker compose pull messenger-worker && docker compose up -d messenger-worker`.
- **The worker exits on purpose, once an hour.** `--time-limit=3600` plus `restart: unless-stopped`
  is the supervisor-free way to bound a slow memory leak. A log ending in a clean shutdown is
  healthy; a container in a *restart loop* is not.
- **`messenger_messages` is created by a migration, not by Messenger.** `MESSENGER_TRANSPORT_DSN`
  carries `auto_setup=0` in every environment, so a missing table is a missed `make migrate` and
  will not be papered over at runtime — which is deliberate, since auto-setup is a schema change
  nobody reviewed, applied by a worker process at an arbitrary moment.

## Challenge pruning (runbook)

> **NOT YET INSTALLED — the crontab line below is documented, not deployed.** Deferred 2026-08-02 by
> decision to the end of the roadmap; see [roadmap.md](./roadmap.md) §*Last — deferred operational
> activations* for the reasoning and the cost. Everything below is the procedure for when it is
> switched on, and is correct; what is not yet true is the present tense. Until then ADR-0012's
> retention policy is written down and **not in force**, and `/health/ready` reports
> `jobs.challenge_pruning.stale: true` with no `last_run` — which here means *"never started"*, not
> *"stopped"*. The command itself is merged and works; run it by hand if a table ever needs it.

Both `Identity` challenge tables grow forever unless something deletes from them.
`muzbar:identity:prune-challenges` is that something, driven by **host cron** — not Symfony
Scheduler ([ADR-0012](./adr/0012-challenge-retention-and-recurring-background-work.md) decision 5;
Constitution §3's Scheduler row is read as scoped by its own `(30-day ad lifecycle)` parenthetical).

**The crontab line. It lives outside git, which is this design's one real cost, so it lives here:**

```cron
17 * * * * cd /home/muzbar-deploy/muzbar.com && docker compose exec -T app php bin/console muzbar:identity:prune-challenges
```

Hourly at minute **17** — off the hour so it never coincides with every other cron on the box.
Hourly rather than daily because it keeps the backlog small enough that a stalled job is detectable
within hours. It targets the **`app`** container deliberately: it is the container the release
verifies is on the deployed image, so the command can never run an image older than the code that was
deployed. *Until 2026-08-02 this sentence rested on `app` being the only container `deploy.yml`
updated at all; the deploy now updates and checks the worker too, so the reason is a guarantee rather
than a side effect.*

### First run — rehearse it, do not discover it

The first real run is the only one that can meet an unbounded backlog. Do this **before** adding the
cron line, and paste both outputs into the verification notes:

```bash
# 1. Report only. Deletes nothing, writes no heartbeat. Read the "Overdue before" column.
make console cmd="muzbar:identity:prune-challenges --dry-run"

# 2. A small, explicit bite. Confirm the row counts move by exactly what you asked for.
make console cmd="muzbar:identity:prune-challenges --limit=100"

# 3. Full runs until "Overdue before" reaches 0. A capped run reports truncated and exits 0;
#    just run it again.
make console cmd="muzbar:identity:prune-challenges"

# 4. Only now, add the crontab line.
```

Exit codes: **0** on success, on a truncated run and on a lock-skip; **1** only on a genuine failure
(Postgres unreachable), logged at `error`.

### What to check when the backlog grows

The backlog — `jobs.challenge_pruning.overdue_verification` / `overdue_reset` in `/health/ready`'s
body — is the **primary** signal, and the only one that cannot be faked by a job that runs and does
nothing. It is ~0 in a healthy system and grows monotonically when nothing runs.

```bash
curl -s localhost:8080/health/ready | jq .jobs.challenge_pruning
#   overdue_* climbing        -> nothing is sweeping. Work down the list below.
#   stale: true               -> no heartbeat for >3 h (three missed runs).
#   last_run: null            -> the job has never run, or Redis was flushed.

crontab -l | grep prune-challenges          # is the line still there? it is not in git.
grep CRON /var/log/syslog | tail            # did cron fire and fail? exec failures land here.
docker compose ps app                       # `exec` fails if the container is down.
docker compose logs app --tail=100 | grep challenge_pruning
redis-cli -a "$REDIS_PASSWORD" GET identity:challenge_pruning:lock   # a stuck lock? it has a 1 h TTL.
make console cmd="muzbar:identity:prune-challenges --dry-run"        # what does it think it would do?
```

Note the two states that look alike and are not: `stale: true` with `overdue_*` at **0** means the
heartbeat is missing (very likely Redis was flushed) while the sweeping is fine; `stale: false` with
`overdue_*` **climbing** should be impossible and means the job is running and failing to delete.

**`/health/ready` never 503s over any of this** and must not be changed to. Readiness answers "should
traffic come here"; a housekeeping job that stopped is not a reason to take the site out of rotation,
and a probe that 503'd over one would have Docker restart a perfectly healthy container in a loop.

### Retention windows, and the backstop they do not have

| Table | Link lifetime | Retention after expiry |
|---|---|---|
| `identity_email_verification_request` | 24 h | **7 days** |
| `identity_password_reset_request` | 1 h | **30 days** |

**The ordering is inverted on purpose** — the longer-lived link keeps its rows for the shorter time.
Retention measures the question a row still answers *after* it stops working, which has nothing to do
with how long it worked: a verification row answers a days-long support question on the
higher-volume table, a reset row answers an incident-review question whose horizon is how long a
seller might go without logging in. Both windows are Domain constants, so changing one is a deploy.

⚠ **These windows and the database-dump schedule must be decided together.** A dump is the *only*
backstop behind a window that turns out too short — once a row is swept, nothing else remembers which
challenge a password was reset from. `make db.dump` is currently **on-demand and unscheduled** (see
*Backups & recovery*, where a daily dump is still a to-do), so today there is no backstop at all.
That is an accepted, recorded risk rather than an oversight.

### GDPR erasure (runbook)

Built by `identity-erasure` ([ADR-0044](./adr/0044-erasure-identity-orchestrates-each-context-deletes-what-it-holds-the-account-row-last.md)).

1. `/admin/users`, find the account, open it, type its email under **Delete account**. It is immediate,
   complete and cannot be undone. An admin account is refused: revoke `ROLE_ADMIN` on the console first.
2. If it answers 500, press it again: every step is idempotent and the account row goes last. Photo files are deleted
   before their listings and places, so after a failure some of them may show missing pictures until the second press.
3. **Not reached — tell the requester if they ask:** database dumps and media archives until you delete them, Sentry and
   container logs until they age out, and mail already delivered. **After restoring an old dump, erase
   again** everyone erased since it was taken (no register is kept, so check the mailbox where the
   requests arrived).
4. **Right after an erase, check for orphans** — a request in flight at that moment can leave a row behind,
   and pressing Delete again is a 404. Every count must be 0. Otherwise a listing without a seller aborts
   the hourly renewal reminders for everybody (`RenewalRemindersForListing`, "no account"):

```sql
SELECT 'listing' AS what, count(*) FROM listing_listing t WHERE NOT EXISTS (SELECT 1 FROM identity_user u WHERE u.id = t.seller_id)
UNION ALL SELECT 'value', count(*) FROM listing_attribute_value t WHERE NOT EXISTS (SELECT 1 FROM listing_listing l WHERE l.id = t.listing_id)
UNION ALL SELECT 'profile', count(*) FROM listing_seller_profile t WHERE NOT EXISTS (SELECT 1 FROM identity_user u WHERE u.id = t.seller_id)
UNION ALL SELECT 'enquiry', count(*) FROM listing_enquiry t WHERE NOT EXISTS (SELECT 1 FROM identity_user u WHERE u.id = t.seller_id) OR NOT EXISTS (SELECT 1 FROM identity_user u WHERE u.id = t.buyer_id)
UNION ALL SELECT 'place', count(*) FROM directory_service_provider t WHERE NOT EXISTS (SELECT 1 FROM identity_user u WHERE u.id = t.owner_id)
UNION ALL SELECT 'alert', count(*) FROM notification_search_alert t WHERE NOT EXISTS (SELECT 1 FROM identity_user u WHERE u.id = t.subscriber_id)
UNION ALL SELECT 'notice', count(*) FROM notification_alert_notice t WHERE NOT EXISTS (SELECT 1 FROM identity_user u WHERE u.id = t.subscriber_id);
```

   For a listing, delete its `listing_attribute_value` rows before the `listing_listing` row.

A new table that holds anything about a person is deleted by its context's `PersonalDataHolder`;
`ErasureCompletenessTest` is red until the table is classified. The pruning job must not acquire an
erase, and `ChallengeIntegrityProbe` must never acquire a delete method.

## Sentry (runbook)

Error tracking is hosted Sentry, EU region, via `sentry-symfony` 5.16.0 / `sentry/sentry` 4.37.0
([ADR-0013](./adr/0013-error-tracking-hosted-sentry-one-capture-path.md)). The capture path is **one**
path: `LoggerInterface` -> Monolog handler at `error`+ -> `SentryEventScrubber` (`before_send`) ->
synchronous HTTPS send. The bundle's own error and Messenger listeners are switched off on purpose
(two paths means duplicate events and two places to get privacy wrong). An empty `SENTRY_DSN` is a
legitimate state, not a fault: the app boots and sends nothing (dev, CI, `docker build`).

### Account setup (owner, once)

1. Create the project at sentry.io in the **EU region** (data residency) and accept the DPA.
2. Project settings: turn **spike protection** on (a quota-exhausting flood becomes a bounded loss,
   not a bill), and add an alert rule **new issue + regression -> e-mail** to the address you read.
3. Copy the project's DSN into the box's `.env` as `SENTRY_DSN=...` (root `.env`, read by both `app`
   and `messenger-worker` through the shared `env_file:`). **Do not** add `SENTRY_RELEASE` — see
   footgun #9. The release is the image's git SHA, baked in at build.
4. Redeploy (or recreate both containers) so they pick up the variable, then run the check below.

### Prove it works: `sentry-check`

```bash
docker compose exec -T app php bin/console muzbar:ops:sentry-check
docker compose exec -T messenger-worker php bin/console muzbar:ops:sentry-check
```

**Run it in both containers.** They are separate processes with separate environments; the worker is
the one the whole slice exists for, and `app` being green says nothing about it. The command logs one
`error` through the real application logger (not `captureMessage()`), with a `token`-keyed value and
a canary e-mail address, flushes, prints the event id and exits 0. It **exits 1 when the DSN is
empty** (or no event id was recorded), so a missing variable is loud rather than a green no-op. In
Sentry, confirm the event arrived with the token `[Filtered]`, the address replaced, `environment:
prod`, and `release` equal to the deployed SHA.

### What leaves the box, and what never does

Anything logged at `error` or above, on any channel, leaves the box after scrubbing. The scrubber is
the **second** line of defence; the first is that code never logs an address or secret.

Sent: exception type, message and stack trace (frame variables removed), `release`, `environment`,
the log context (including `user_id`, a UUIDv7 — pseudonymous, sent knowingly under the DPA), the
route-derived transaction name, and an allowlisted subset of request headers (`user-agent`, `accept`,
`accept-language`, `content-type`, `host`).

Never sent: request bodies, cookies, query strings, the `user` object, `Referer`, `Authorization`,
`X-Forwarded-For`, breadcrumbs, e-mail addresses (replaced in every string), and the token path
segment of `/reset-password/{token}` and `/verify-email/{token}`. Client faults (any 4xx
`HttpException`) are dropped entirely; 5xx are kept. Retries are not reported — Messenger logs them at
`warning` — only exhausted failures (`critical`).

Facts verified during implementation, worth knowing when reading an event:

- **Log context arrives at `extra['monolog.context']`**, not at the top level of the event.
- The scrubber's key denylist (applied recursively, case-insensitive) is
  `/pass|token|secret|sess|cookie|csrf|auth|email|dsn/i`. It originally lacked `sess`, so a
  `PHPSESSID` key slipped through; `user_id` is deliberately not matched.
- **A Messenger exhausted failure has Messenger's raw `{class}`/`{error}` template as its message**
  (the placeholders are not interpolated into the event message). Sentry groups the issue by
  exception, so grouping is unaffected; read the message class and error from the context.
- **`/verify-email/sent` and `/verify-email/resend` appear as `/verify-email/[Filtered]`**, by design:
  the token-segment rule cannot tell a route word from a token, and over-filtering is the safe error.
- **Request data in production events is unverified.** Whether a prod event carries the URL and
  headers depends on the SDK's `RequestIntegration`, which reads the global `SentrySdk` hub; test
  events had none. Check this at the first real deploy (task T15) and record what you see.

### Cost of an outage at Sentry

Sends are **synchronous**, with a 1 s connect timeout and a 2 s overall timeout (SDK defaults are
2 s / 5 s). A Sentry outage therefore adds at most about 2 s to a request that is already failing, and
never fails it. A 429 (quota) drops events silently on Sentry's side; the log lines are unaffected.

### What Sentry does not see

- **Crash loops and failures before the kernel boots** (a container that dies on a missing env var,
  a broken image). No Monolog handler exists yet, so there is no event. The deploy's image check and,
  later, queue-age readiness (Phase 2; see footgun #7) own this.
- A **stopped** worker. Sentry reports errors the worker raises; it cannot report a worker that is
  not running. Check `docker compose ps messenger-worker` as in the queue runbook.
- Anything below `error` — including every `warning` retry line.

## Google sign-in (runbook)

Google sign-in is knpu's `OAuth2PKCEClient` over league's Google provider
([ADR-0014](./adr/0014-google-sign-in-linked-identities-on-the-user-aggregate.md)). Empty
`GOOGLE_CLIENT_ID` is a legitimate state (every kernel boots), but `/connect/google` then logs one
`error` (→ Sentry) and bounces to `/login` — and the **deploy smoke check fails**.

### Google Cloud Console (owner, once)

1. APIs & Services → **OAuth consent screen**: External, app name *muzbar*, scopes **`openid` and
   `email` only** (no `profile` — GDPR minimisation, AC-21). Publish it (Testing mode limits sign-in
   to listed test users).
2. **Credentials → Create OAuth client ID → Web application.** Authorised redirect URIs, exactly:
   - `https://muzbar.com/connect/google/check` (prod)
   - `http://localhost:8080/connect/google/check` (dev)

   No JavaScript origins are needed (server-side flow).
3. Put the client id and secret in the box's root `.env` as `GOOGLE_CLIENT_ID=…` and
   `GOOGLE_CLIENT_SECRET=…`; for dev, in `src/.env.local` (never committed).
4. Redeploy / recreate `app`. Then:
   `curl -sI https://muzbar.com/connect/google | grep -i ^location` must show
   `redirect_uri=https%3A%2F%2Fmuzbar.com%2Fconnect%2Fgoogle%2Fcheck` and
   `code_challenge_method=S256`. That is exactly what `deploy.yml`'s smoke check asserts.

### When it breaks

- `redirect_uri=http%3A…` → `trusted_proxies` is not applied. First check
  `docker compose exec app printenv TRUSTED_PROXIES`: it must be the full CIDR list from
  `.env.example` (the 2026-11-14 cause — the box `.env` simply lacked it). Then `APP_ENV=prod`, then
  Traefik sending `X-Forwarded-Proto`. Google answers
  `redirect_uri_mismatch`.
- Every callback fails with an `IdentityProviderException` in Sentry → wrong/rotated secret, or the
  redirect URI in the Console differs by a character.
- Every callback fails at `warning` (`InvalidStateException` / `missing_pkce_verifier`) → sessions are
  not surviving the round trip: Redis down, or the session cookie is not being sent back
  (`SameSite`/domain).

## Catalog: one-off pre-deploy check for `catalog-schema-inheritance`

[ADR-0018](./adr/0018-schema-inheritance-derived-along-the-lineage-codes-unique-per-branch.md)
decision 7. Slice 2 allowed the same attribute code on a category **and** on one of its
descendants; from slice 3 on that is a C-21 violation. There is **no migration** — the schema does
not change, and a migration that `RAISE`d would block the deploy behind data only an admin can fix.
So, **once, before the first deploy of this slice**, run the read-only detection query on prod:

```bash
# On the box (hand-run compose needs MUZBAR_IMAGE set, as for any manual op).
docker compose exec app php bin/console dbal:run-sql "WITH RECURSIVE anc (category_id, ancestor_id, n) AS (SELECT id, parent_id, 1 FROM catalog_category WHERE parent_id IS NOT NULL UNION ALL SELECT anc.category_id, c.parent_id, anc.n + 1 FROM anc JOIN catalog_category c ON c.id = anc.ancestor_id WHERE c.parent_id IS NOT NULL AND anc.n < 5) SELECT lower_a.code, upper_a.category_id AS ancestor, lower_a.category_id AS descendant FROM anc JOIN catalog_attribute upper_a ON upper_a.category_id = anc.ancestor_id JOIN catalog_attribute lower_a ON lower_a.category_id = anc.category_id AND lower_a.code = upper_a.code"
```

It lists every pair of attributes sharing a code where one's category is a proper ancestor of the
other's. Sibling-branch reuse ("pickups" under *Guitars* and under *Bass*) is lawful and is not
listed.

- **Zero rows → deploy.**
- **Any row → recode one attribute of each pair in `/admin` first**, then re-run until empty.

If a pair slips through anyway, nothing breaks: the attribute pages list both, and the only effect is
that a define, recode or move on that branch **involving the duplicated code** is refused (naming
it) until one is recoded; writes with any other code go through. The query is not trusted on faith: `PreDeployDuplicateCodeQueryTest` runs it verbatim
against a planted ancestor/descendant pair and a lawful sibling reuse. If you edit the query here,
edit it there.

## Listing: the deploy window for `listing-draft`

[ADR-0019](./adr/0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md).
The deploy runs `up -d` and **then** `doctrine:migrations:migrate` ([cicd.md](./cicd.md)). For the
seconds between the two, the new code queries `listing_listing`, which does not exist yet: the
Catalog guards C-23/C-24 (admin category **create, move, delete**) and every `/sell` page answer
**500** (and each reaches Sentry). **Accepted** — admin-only plus a page nobody links to yet, for
seconds — and not engineered around. It ends when `migrate` completes; if it does not end, the
migration failed: run `migrate` by hand. No pre-deploy query and no backfill: no listing exists
anywhere before this slice, so every category is trivially consistent with C-23/C-24.

**`listing-attribute-values` widens the same window**
([ADR-0020](./adr/0020-attribute-values-parts-of-listing-validated-against-catalog-schema-guarded-by-refusal.md)).
Until `migrate` creates `listing_attribute_value`, the draft **edit page** (GET and POST) — and
`/sell` create, because every `save()` rewrites the value rows and every load hydrates them — admin
**attribute delete** (C-25), **option remove** (C-26) and **category move** (C-27) answer **500**.
Same verdict and same cure: accepted, seconds long, ends when `migrate` completes. No backfill: no
value exists before this slice, so every guard trivially holds.

**`listing-publish` reopens it for one column**
([ADR-0021](./adr/0021-listing-lifecycle-in-the-aggregate-completeness-on-public-writes-dispatch-after-commit.md)).
Until `migrate` adds `listing_listing.published_at`, everything that loads a listing — every
Doctrine hydration (the edit page GET and POST, `/sell` create, withdraw) and every
`DbalSellerDrafts` read ("Your listings", the new public page `/listings/{id}`) — answers **500**
(each reaches Sentry). The admin side is **not** in it this time: Catalog's guards count rows and
never name the column. Same verdict and same cure: accepted, seconds long, ends when `migrate`
completes. The migration is one nullable `ADD COLUMN` — no backfill, no status DDL (`status` was
already `varchar(16)`): every pre-existing row is a draft, and `published_at IS NULL` is exactly
right for a listing never published (L-16). When checking the column by hand, its introspected
default reads `NULL::timestamp with time zone`, not a literal `NULL` — both mean "no default".

**`listing-schema-drift` reopens it for two columns, and this time on both sides**
([ADR-0022](./adr/0022-schema-drift-archive-reserved-names-dormant-values.md)). Until `migrate` adds
`archived_at` to `catalog_attribute` and `catalog_attribute_option` (migration
`Version20261121224833`), every Doctrine load of an `Attribute` or `AttributeOption` and every query
naming the column — `schemaOf()`, `effectiveFor()`, `archivedDefinedOn()`, `optionsFor()` — answers
**500** (each reaches Sentry): the admin attribute pages and their POSTs, the seller's edit page and
its POSTs (save and publish), and the public listing page. `/sell` create and "Your listings" are
not in it: neither reads an attribute. Same verdict and same cure: accepted, seconds
long, ends when `migrate` completes. Two nullable `timestamptz(0)` `ADD COLUMN`s — no backfill (every
existing row is active, `NULL`), no index, no pre-deploy query: no value is dormant before the first
archive or move, so prod is consistent after this deploy on its own. Retiring C-27 needs no data
change.

**`listing-expiry` reopens it for one column, and this time `/browse` is in it**
([ADR-0031](./adr/0031-listing-expiry-a-predicate-on-a-stored-instant-renew-rechecks-like-publish.md)).
Until `migrate` adds `listing_listing.expires_at` (migration `Version20261202163333`), every Doctrine
load of a `Listing`, every `DbalSellerDrafts` read ("Your listings", the edit page, the public page,
the contact page) **and every `/browse` request** answer **500** (each reaches Sentry). Same verdict
and same cure: accepted, seconds long, ends when `migrate` completes. Nothing links to `/browse`
publicly yet (`/` is still the coming-soon stub). The backfill and its checks are the next section.

## Listing: `expires_at` backfill (`listing-expiry`)

[ADR-0031](./adr/0031-listing-expiry-a-predicate-on-a-stored-instant-renew-rechecks-like-publish.md),
plan D10. The migration adds `expires_at` and sets it to **migration time + 30 days** on every row
with a `published_at` (published **and** withdrawn) — never `published_at + 30 d`, which would hide
every listing older than 30 days on deploy. It is idempotent (`WHERE expires_at IS NULL`) and does
not fire the search-text trigger.

```bash
# On the box (hand-run compose needs MUZBAR_IMAGE set, as for any manual op).
Q="docker compose exec app php bin/console dbal:run-sql"
# 1. Pre-deploy (optional): the baseline.
$Q "SELECT count(*) FROM listing_listing WHERE status = 'published'"
# 2. Post-deploy: must be 0, and the second must equal the baseline.
$Q "SELECT count(*) FROM listing_listing WHERE published_at IS NOT NULL AND expires_at IS NULL"
$Q "SELECT count(*) FROM listing_listing WHERE status = 'published' AND expires_at >= now()"
```

`now()` is fine here: a human is asking the database. (The application never uses it: "now" is the
`Clock`'s, bound as a parameter.)

**After a rollback to the previous image, then a redeploy:** the old code publishes rows with
`expires_at` NULL, which the new code treats as not live (hidden). Step 2's first query finds them;
re-run the backfill by hand — it changes only those rows:

```bash
$Q "UPDATE listing_listing SET expires_at = date_trunc('second', now()) + interval '30 days' WHERE published_at IS NOT NULL AND expires_at IS NULL"
```

Result log:

| Date | Baseline (published) | Post-check (NULL / live) | Action |
|---|---|---|---|
| | | | |

## Listing: renewal reminders (runbook)

[ADR-0032](./adr/0032-renewal-reminders-on-scheduler-a-claim-then-mail-in-one-transaction.md). Three
days before a live listing's `expires_at`, its seller gets one mail ("… stops being public on 5 January
2027") with one link, `<DEFAULT_URI>/sell/drafts` — "Your listings", where Renew is the existing
button. Once per period: `listing_listing.renewal_reminded_for` holds the `expires_at` the mail warned
about, and a renew moves `expires_at` forward, so the next period is due again with no reset.

**What runs it: Symfony Scheduler, inside `messenger-worker`** — not cron. The schedule is code
(`src/src/Infrastructure/Scheduling/DefaultSchedule.php`), shipped in the image and on after every
deploy: one `RunCommandMessage('muzbar:listing:remind-renewals')`, **hourly at :23 UTC**. The worker
consumes `scheduler_default` before `async` (`docker-compose.yml`), so a mail backlog cannot starve a
tick. The command is the one entry point, so a hand run is the same code:

```bash
make console cmd="muzbar:listing:remind-renewals --limit=50"   # a small, explicit bite
make console cmd="muzbar:listing:remind-renewals"              # a full run (--limit defaults to 500)
make console cmd="debug:scheduler"                             # the task and its next run date
curl -s localhost:8080/health/ready | jq .jobs.renewal_reminders
docker compose logs messenger-worker --tail=200 | grep renewal_reminders   # scheduled runs log here
```

Exit codes: **0** on success, including a run that hit `--limit` (it says so; the next hour
continues); **2** for a bad `--limit` (nothing run); **≠ 0** on a genuine failure — the exception
propagates, and no heartbeat is written. In the worker a failed tick is logged `critical` **twice**
(the `console` channel's "Error thrown while running command" and Messenger's "Removing from
transport after 0 retries"), so it reaches Sentry as two issues. It is **not retried and never lands
in `failed`** — `scheduler_default` is not declared under `framework.messenger.transports`, so it has
no retry strategy and no failure sender; `messenger:failed:retry` cannot rerun it and
`jobs.messenger.failed` does not count it. The next hourly tick is the retry. **Never declare
`scheduler_default` under `transports:`** (e.g. to change its serializer): it would inherit the
retry strategy and the global `failure_transport`, a retry would call `SchedulerTransport::send()`
(which throws inside the worker's failure listener), and exhausted ticks would land in `failed`,
where a retry reruns the command. There is **no run
lock**: overlapping runs (a hand run during a tick) are safe, because each listing is claimed by a
compare-and-set `UPDATE` that exactly one of them wins.

**Stopping the worker stops reminders as well as mail.** Nothing replays the missed ticks, and
nothing needs to: the selection is "due and not yet reminded", not "due this hour", so the first
tick after a restart catches up (500 per hour).

### Reading `jobs.renewal_reminders`

```json
"renewal_reminders": {"stale": false, "last_run": "2026-12-02T23:23:00+00:00", "age_seconds": 412, "overdue": 0}
```

- **`overdue`** — the signal to trust: live listings that have been due for a reminder for **at least
  3 hours** and still have none. It is the selection's own predicate with the window moved back by
  3 h, so the two cannot disagree, and no run that does nothing can fake it. ~0 while healthy.
- **`stale`** — `true` when the heartbeat is older than **10 800 s** (three missed ticks), or absent,
  or unreadable. Never the status code: `/health/ready` stays 200.
- **`last_run` / `age_seconds`** — the last *successful* run; `null` when it never ran or Redis was
  flushed.

The look-alikes, as for pruning: `stale: true` with `overdue: 0` is a missing heartbeat (Redis
flushed, or no successful run since deploy) while nothing is late; `stale: false` with `overdue`
**climbing** means runs succeed and claim nothing — the predicate has rotted. Worker stopped looks
like `stale: true` **and** `jobs.messenger.stale: true` once a mail waits 10 minutes.

**Second external keyword monitor (owner, once after the first deploy):** beside the `messenger`
one, alert when the body **contains** exactly

```
"renewal_reminders":{"stale":true
```

— never a bare `"stale":true` (`challenge_pruning.stale` is true until its cron exists). The key
order is pinned by `HealthRenewalRemindersTest`. It cannot be `true` in a healthy box once the worker
has run a tick, so it is safe to turn on an hour after the deploy.

### The first-deploy wave

`listing-expiry`'s backfill set every then-published listing's `expires_at` to **the same second**
(its deploy + 30 days), so 27 days after that deploy the whole cohort becomes due in one hour. The
first tick reminds 500 and logs `truncated: true`; each following hour takes 500 more. **Check
`overdue` returns to 0 within a few hours** of the wave (or of this slice's deploy, if it lands after
the wave opened). A count that stays flat across ticks is the "runs and claims nothing" case above.

```bash
# On the box: how big is the cohort, and how much is still unreminded?
Q="docker compose exec app php bin/console dbal:run-sql"
$Q "SELECT expires_at, count(*) FROM listing_listing WHERE status = 'published' GROUP BY 1 ORDER BY 2 DESC LIMIT 3"
$Q "SELECT count(*) FROM listing_listing WHERE status = 'published' AND expires_at >= now() AND expires_at <= now() + interval '3 days' AND renewal_reminded_for IS DISTINCT FROM expires_at"
```

| Date | Cohort size | overdue at wave + 1 h | overdue back to 0 at | Notes |
|---|---|---|---|---|
| | | | | |

### Redis keys written by background jobs

None has a pool or namespace (raw Predis), so `ClearsRateLimiters` cannot see them; DAMA does not
roll them back. Deleting one is harmless in production (it changes only what `/health/ready` reports)
— **except a pruning lock**, which makes the next run skip and exit 0 until its TTL.

| Key | Written by | TTL | Test trait |
|---|---|---|---|
| `identity:challenge_pruning:lock` | `prune-challenges`, during a run | 1 h | `ClearsPruningState` |
| `identity:challenge_pruning:last_run` | `prune-challenges`, after a run | none | `ClearsPruningState` |
| `listing:renewal_reminders:last_run` | `remind-renewals`, after a successful run | none | `ClearsRenewalReminderState` |

## Listing: one-off pre-deploy check for `search-range-facets`

[ADR-0019](./adr/0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md)
2026-11-23 amendment, [ADR-0024](./adr/0024-price-is-compared-only-within-one-currency.md). `UAH`
left `Currency`'s allow-list. A stored `listing_listing` row with `price_currency = 'UAH'` would no
longer hydrate: a **500** (and a Sentry event) on its page, its seller's list, and **every `/browse`
page whose hits include it**. There is no migration and no database guard (ADR-0019 amendment, point
3). So, **once, before the first deploy of this slice**, run on the box:

```bash
# On the box (hand-run compose needs MUZBAR_IMAGE set, as for any manual op).
docker compose exec app php bin/console dbal:run-sql "SELECT count(*) FROM listing_listing WHERE price_currency = 'UAH'"
```

- **`0` → deploy.**
- **Non-zero → stop.** The owner decides, per row, to re-price (another currency) or delete, before
  the deploy. Never after: the broken reads start the moment the new image serves.

Result log (fill in **before** the deploy):

| Date | Count | Action |
|---|---|---|
| | | |

## Search: ADR-0024's revisit trigger (price across currencies)

[ADR-0024](./adr/0024-price-is-compared-only-within-one-currency.md) filters price within one chosen
currency. Revisit it (option C, live rates, as its own ADR) when **one top-level category holds ≥ 2
currencies each with ≥ 20 % of its published listings**. Run after launch, now and then:

```bash
docker compose exec app php bin/console dbal:run-sql "WITH RECURSIVE tree (id, root) AS (SELECT id, id FROM catalog_category WHERE parent_id IS NULL UNION ALL SELECT c.id, t.root FROM catalog_category c JOIN tree t ON c.parent_id = t.id), per AS (SELECT t.root, l.price_currency, count(*) AS n FROM listing_listing l JOIN tree t ON t.id = l.category_id WHERE l.status = 'published' GROUP BY 1, 2), share AS (SELECT root, price_currency, n::numeric / sum(n) OVER (PARTITION BY root) AS s FROM per) SELECT root, count(*) AS currencies FROM share WHERE s >= 0.2 GROUP BY root HAVING count(*) >= 2"
```

Zero rows → A still holds. Any row → that top-level category (by id) has met the trigger.

## Search: full-text — pre/post-deploy (`search-full-text`)

[ADR-0025](./adr/0025-full-text-search-trigger-maintained-text-table-parser-built-query.md). The
migration runs `CREATE EXTENSION unaccent` and `CREATE EXTENSION pg_trgm`, adds `search_fold()`,
`search_tsquery()`, the `search_listing_text` table and the trigger `trg_search_listing_text` on
`listing_listing`, and fills the table for every existing listing. Doctrine sees none of it.

**Before the first deploy of this slice**, on the box (hand-run compose needs `MUZBAR_IMAGE`):

```bash
docker compose exec app php bin/console dbal:run-sql "SELECT name FROM pg_available_extensions WHERE name IN ('unaccent','pg_trgm')"
docker compose exec app php bin/console dbal:run-sql "SELECT rolsuper FROM pg_roles WHERE rolname = current_user"
```

- **Both names, and `t` → deploy.** If `rolsuper` is `f`, the role still needs `CREATE` on the
  database (both extensions are *trusted*); without it the migration fails and the deploy stops
  before switching.

**After the deploy** — every listing has a text row:

```bash
docker compose exec app php bin/console dbal:run-sql "SELECT count(*) FROM listing_listing l WHERE NOT EXISTS (SELECT 1 FROM search_listing_text t WHERE t.listing_id = l.id)"
```

`0` → done. Non-zero → run the rebuild below and check again.

**Rebuild** (re-runs the trigger for every row; the backfill is the same statement):

```bash
docker compose exec app php bin/console dbal:run-sql "UPDATE listing_listing SET title = title"
```

Run it after a **PostgreSQL major upgrade** (the `unaccent` rules may change) and after any change
to `search_fold()`, `search_tsquery()` or the text search configuration. It takes a row lock on
every listing for the length of the statement.

**Restore:** `pg_dump -Fc` includes the extensions, functions and trigger; the functions call
`public.unaccent` / `public.search_fold` schema-qualified so they work under `pg_restore`'s empty
`search_path`. Check the "after" query on the next restore rehearsal.

Result log (fill in **before** the deploy, and the after-count right after it):

| Date | Extensions | rolsuper | Missing text rows after |
|---|---|---|---|
| | | | |

## Search: latency benchmark (`search-benchmark`)

[ADR-0026](./adr/0026-search-latency-proven-on-a-seeded-benchmark-database-on-the-box.md). The
verdict runs **on the box**, with the **deployed image**, against a scratch **`muzbar_bench`** on the
production PostgreSQL server, which is **dropped afterwards**. Local runs (same commands, a locally
built production image) are iteration only. Never point any of this at `muzbar`.

**Never reuse a seeded `muzbar_bench` older than 30 days** (`listing-expiry`, ADR-0031): every bench
listing has expired by then, so `/browse` measures an empty catalogue. Drop it and reseed.

The pieces: `docker-compose.bench.yml` (`app-bench` + `nginx-bench`, internal network
`muzbar_bench`, no ports, no Traefik, `SENTRY_DSN` empty), `bench/search.js` (k6, three modes), and
`muzbar:search:seed-benchmark` (in the image). The box has none of these files: copy them next to
`docker-compose.yml` for the run (`scp docker-compose.bench.yml bench/search.js …`, keeping the paths).

```bash
export MUZBAR_IMAGE=ghcr.io/<owner>/muzbar:<deployed sha>      # locally: docker build --target production -f docker/php/Dockerfile -t muzbar-app:bench . && export MUZBAR_IMAGE=muzbar-app:bench
B="docker compose -f docker-compose.yml -f docker-compose.bench.yml"   # NEVER `$B down` — it stops production too
K6="docker run --rm --user $(id -u):$(id -g) --network muzbar_bench -v $PWD/bench:/bench grafana/k6:1.0.0 run --quiet"
mkdir -p bench/out
```

**1. Pre-check** (log it): superuser (for `auto_explain`), the extensions, the box, its load.

```bash
docker compose exec app php bin/console dbal:run-sql "SELECT rolsuper, rolcreatedb FROM pg_roles WHERE rolname = current_user"
nproc; free -m; uptime
sha256sum bench/search.js    # must equal `git show main:bench/search.js | sha256sum` — a stale copy measures old scenarios
```

`rolsuper` `f` → `auto_explain` cannot be enabled: the explain pass falls back to `EXPLAIN (ANALYZE,
BUFFERS)` replays in **local** dev, and the log says so. `rolcreatedb` `f` too → stop.

**2. Create, migrate, seed, `ANALYZE`** (10 000 published ≈ 5–15 min; progress on stderr):

```bash
$B up -d --no-deps app-bench nginx-bench
$B exec -T app-bench php bin/console doctrine:database:create
$B exec -T app-bench php bin/console doctrine:migrations:migrate -n
$B exec -T app-bench php bin/console muzbar:search:seed-benchmark --listings=10000 --expired=10000 --seed=1 > bench/out/scenarios.json
docker compose exec -T postgres sh -c 'psql -U "$POSTGRES_USER" -d muzbar_bench -c ANALYZE'
```

The seeder refuses any database not named `*_bench`/`*_test<n>` and a non-empty one ("drop and
re-create it"). **Seed only through `app-bench` (prod, debug off)**: under a debug kernel Doctrine's
`BacktraceDebugDataHolder` keeps every statement of the seed and runs out of memory. Every `published_at` falls within the seeding minutes — fine for the sort, worth a
note if a `published_at` index is ever weighed — except the `--expired` rows (`phase2-gate`), which are
published 31–365 days in the past through the real handlers (the process clock is moved back for each
and restored after), so they are `published` and **not live**, as a real market's expired gear is
(ADR-0031). Scenario URLs are built from live rows only. `--expired=0` reproduces the 2026-11-28 seed
exactly; budget ~8 min for `--expired=10000`.

**Locations and B10 (`search-near`, ADR-0040).** ~80 % of every kind of listing (live, expired,
draft, withdrawn) is located within ±0.5° of one of ten European cities, drawn from `crc32b` of the
seed and the row — never `mt_rand`, so B1–B9 for a seed are what they were. **B10** is the radius
filter, gating: near-only at 25 km and **250 km** around the densest cluster, and a root category +
50 km. **Watch item: B10's 250 km URL** — the near clause has no index (ADR-0040 D10), so it is a
seq scan over `listing_listing` with four trig calls per located row, expired rows included. Record
its plan with the row count; if it fails, the first step is ADR-0040's `ponytail:` (a latitude band
over a partial btree), re-measured — never an expression index.

```bash
grep -B4 -A16 'location_latitude' bench/out/plans.log | grep -E '"Node Type"|"Actual Rows"|"Rows Removed by Filter"'  # B10's scan
```

**Photos (`listing-photos`, ADR-0047 decision 6).** Three listings in four get 1–5 photo rows (hashes of the seed and row, never
`mt_rand`, so B1–B10's URLs and matches are unchanged; no files). **Watch item: B1**, which scans the whole, now wider,
`listing_listing`. If a scenario fails, read its plan first; the likely fix is to fetch the 24 covers after the `LIMIT`.

**Seeding fills `muzbar_bench.messenger_messages`** — `ListingPublished`'s listener (ADR-0034) enqueues
one `MatchSearchAlerts` per publish, ~20 000 rows, never consumed, dropped with the database. The bench
database has no alerts, so nothing would match anyway — but **never run `messenger:consume` in
`app-bench`**: it carries the production `MAILER_DSN` through `env_file: .env`.

**3. Service pass** (1 client, 50 requests per scenario — diagnosis, no gate):

```bash
$K6 -e BENCH_MODE=service --summary-export /bench/out/service.json /bench/search.js
```

**4. Explain pass** — `auto_explain` on `muzbar_bench` only, plans into the postgres log:

```bash
printf '%s\n' \
  "ALTER DATABASE muzbar_bench SET session_preload_libraries = 'auto_explain';" \
  "ALTER DATABASE muzbar_bench SET auto_explain.log_min_duration = 0;" \
  "ALTER DATABASE muzbar_bench SET auto_explain.log_analyze = on;" \
  "ALTER DATABASE muzbar_bench SET auto_explain.log_buffers = on;" \
  "ALTER DATABASE muzbar_bench SET auto_explain.log_format = 'json';" \
| docker compose exec -T postgres sh -c 'psql -U "$POSTGRES_USER" -d postgres'   # no heredoc: a pasted one can hang at `>`
SINCE=$(date -u +%Y-%m-%dT%H:%M:%SZ)
$K6 -e BENCH_MODE=explain /bench/search.js
docker compose logs --no-log-prefix --since "$SINCE" postgres > bench/out/plans.log
docker compose exec -T postgres sh -c 'psql -U "$POSTGRES_USER" -d postgres -c "ALTER DATABASE muzbar_bench RESET ALL"'
```

Every FPM request opens a fresh connection, so the settings apply at once and only to `app-bench`.
**Reset before the load pass** — `log_analyze` timing overhead would pollute it. Reading the log:

```bash
grep -c '"Plan":' bench/out/plans.log                                   # statements planned (≤ 5 + k per request)
grep -o 'duration: [0-9.]* ms' bench/out/plans.log | sort -k2 -n | tail  # the slowest statements
grep -A12 '"Node Type": "Seq Scan"' bench/out/plans.log | grep -E '"Relation Name"|"Actual Rows"|"Plan Rows"'
grep -B2 -A12 'title_folded' bench/out/plans.log | grep -E '"Plan Rows"|"Actual Rows"'  # B7: trigram estimate vs actual
grep -A20 '"Relation Name": "listing_listing"' bench/out/plans.log | grep '"Rows Removed by Filter"'  # the expired share the live predicate drops
docker compose exec -T postgres sh -c 'psql -U "$POSTGRES_USER" -d muzbar_bench -c "SELECT count(*) FILTER (WHERE l.expires_at >= now()) AS live, count(*) AS all_rows FROM search_listing_text t JOIN listing_listing l ON l.id = t.listing_id"'
```

`search_listing_text` has no status or expiry column, so B6/B7's text scans read every expired row
too. A failing text scenario is **not** fixed by S-19's partial index on `listing_listing`; it is a
live-only text table or a retention decision — its own slice (ADR-0026 d.4).

**`auto_explain`'s `duration` is execution only — planning is invisible to it.** If a scenario's
service time is far above its statements' sum, measure planning: `ALTER DATABASE muzbar_bench SET
log_min_duration_statement = 0`, one request, then sum the log's `parse` / `bind` / `execute`
durations (pdo_pgsql plans unnamed statements at **bind**), and `RESET ALL`. That is how B9's
1.5 s was found.

A seq scan on `listing_attribute_value` or `search_listing_text` in a gating scenario is recorded
**with its row count and the planner's reason**, not "fixed" (ADR-0026 d.3).

**5. Load pass — the verdict** (≈ 7 min; exit code 0 = PASS). 10 requests/s arriving per scenario
(ADR-0026 amendment 2026-11-25); a dropped arrival in B1–B8 or B10 fails it like a slow answer:

```bash
uptime
$K6 -e BENCH_MODE=load --summary-export /bench/out/load.json /bench/search.js; echo "exit=$?"
uptime
```

**The PHP-FPM pool stays the image's default (`pm.max_children = 5`).** On 2026-11-25 a 12-child
pool (copied into `app-bench` only, then `$B restart app-bench`) was 2 % *slower* with load average
12.5 against 5.8: five children already keep 4 cores busy, so more only moves the queue into the
CPU's run queue. Re-measure this way before ever sizing a pool, and only on a box with more cores.

A run whose load average **before it starts** exceeds the core count is repeated, not used (the run
itself drives the load above the core count — that is the measurement, not noise). The per-scenario numbers are
the `http_req_duration{bn:Bn,phase:measure}` lines; service numbers are `http_req_duration{bn:Bn}`
in `service.json`.

**The checks bite** (AC-8, once): migrate an empty `muzbar_bench` (no seed), run the service pass
with the same `scenarios.json` → it must **fail** (`checks` and/or `http_req_failed` thresholds).

**6. Clean up** (AC-14):

```bash
$B rm -sf app-bench nginx-bench
docker compose exec -T postgres sh -c 'dropdb -U "$POSTGRES_USER" --force muzbar_bench'
docker volume rm muzbar_bench_public; docker network rm muzbar_bench
docker compose exec app php bin/console dbal:run-sql "SELECT datname FROM pg_database"   # no muzbar_bench
rm docker-compose.bench.yml; rm -r bench                                                     # box only
unset MUZBAR_IMAGE   # left exported, a bare `docker compose up` moves production to the bench image
```

Results log (one row per run; the box decides, local rows are marked as such):

| Date | Where | Image SHA | Cores/RAM | Published | Scenario | Service p50/p95 | Load p50/p95/max | req/s | Failures | Slowest statement · top node | Verdict | Changes |
|---|---|---|---|---|---|---|---|---|---|---|---|---|
| 2026-11-24 | **local** (iteration) | `b124c97`+, local prod build | 12 / dev box | 10 000 (+1 000 draft, 500 withdrawn; seed 168 s, 46 MB flat) | B1 | 31 / 37 ms | 504 / 606 / 1 029 ms | 74 total | 0 | ≤ 56 ms any statement (explain pass, 414 statements) | **FAIL** (queueing) | none |
| | | | | | B2 | 51 / 59 | 977 / 1 185 / 1 730 | | 0 | | FAIL | |
| | | | | | B3 | 46 / 58 | 888 / 1 058 / 1 837 | | 0 | | FAIL | |
| | | | | | B4 | 57 / 69 | 1 024 / 1 115 / 2 120 | | 0 | | FAIL | |
| | | | | | B5 | 41 / 46 | 755 / 895 / 1 579 | | 0 | | FAIL | |
| | | | | | B6 | 40 / 43 | 757 / 852 / 1 340 | | 0 | | FAIL | |
| | | | | | B7 | 47 / 89 | 975 / 1 175 / 2 003 | | 0 | | FAIL | |
| | | | | | B8 | 50 / 60 | 977 / 1 213 / 2 038 | | 0 | | FAIL | |
| | | | | | B9 | 1 737 / 1 954 | 30 593 / 33 664 / 34 149 (n = 14) | | 0 | execution 18 ms total; **bind (planning) 1 511 ms** over 24 statements | reported | |

| 2026-11-25 | **box** (verdict) | `5ec2bb6` (branch build; also deployed to production by mistake — no code difference from `main` but the seeder — and rolled back to `0083f89` the same day) | 4 shared vCPU / 7.7 GB, no swap; load 0.22 before | 10 000 (+1 000 draft, 500 withdrawn) | B1 | 33 / 40 ms | 546 / 618 / 1 210 ms | 91 | 0 | 6.4 ms · Seq Scan `listing_listing` (11 500 rows, the whole table: B1 is everything) | **FAIL** (CPU-bound) | none |
| | | | | | B2 | 54 / 67 | 856 / 994 / 1 610 | 58 | 0 | 18.3 ms · Hash Join (count, subtree) | FAIL | |
| | | | | | B3 | 52 / 65 | 811 / 887 / 1 580 | 62 | 0 | 18.9 ms · Hash Join | FAIL | |
| | | | | | B4 | 68 / 81 | 985 / 1 078 / 1 840 | 51 | 0 | 9.3 ms · Nested Loop over `idx_listing_attribute_value_option` | FAIL | |
| | | | | | B5 | 51 / 57 | 732 / 864 / 1 520 | 68 | 0 | 10.5 ms · Hash Join | FAIL | |
| | | | | | B6 | 51 / 57 | 804 / 871 / 1 620 | 62 | 0 | 18.1 ms · Hash Join over Seq Scan `search_listing_text` | FAIL | |
| | | | | | B7 | 91 / 102 | 1 307 / 1 413 / 2 540 | 38 | 0 | 57.5 ms · Hash Join over Seq Scan `search_listing_text` (trigram, 52 ms) | FAIL | |
| | | | | | B8 | 58 / 67 | 854 / 1 021 / 1 700 | 58 | 0 | 17.6 ms · Hash Join | FAIL | |
| | | | | | B9 | 1 588 / 1 728 | 28 312 / 34 248 / 34 920 (n = 31) | | 0 | execution 26 ms; **bind (planning) 1 423 ms** of a 1.56 s request | reported | |
| 2026-11-25 | box, pool 12 | same | same; load 12.5 after (5.8 with 5 children) | same | B1–B8 | — | p95 645 / 1 030 / 1 023 / 1 103 / 844 / 1 006 / 1 551 / 1 003 ms | −2 % total | 0 | — | FAIL, **worse** | `pm.max_children = 12` in `app-bench` only; not shipped |
| 2026-11-27 | box, **invalid** | `fedc5f8` | same | same | B1–B8 | — | B1 534 / 624 / 993 ms … B7 1 280 / 1 430 / 2 640 ms | 92 (B1) | 0 | — | not used | the box still held the first run's **closed-loop** `search.js`: 50 clients again, not 10 req/s (2 778 B1 samples, no `dropped_iterations`). Reproduced 2026-11-25 within ~1 %. Runbook R1 now `grep`s the box's copy |
| 2026-11-28 | **box** (verdict, 10 req/s arriving — ADR-0026 amendment 2026-11-25) | `fedc5f8` (production, `main`) | 4 shared vCPU / 7.7 GB (5.1 GB available), no swap; 15-min load 0.67 at the end of the run | 10 000 (+1 000 draft, 500 withdrawn; seed 214 s, 46 MB flat; `--seed=1`) | B1 | — (not re-run) | 38 / 46 / 52 ms (n = 300) | 10 arriving | 0 | — (no explain pass) | **PASS** | none |
| | | | | | B2 | | 62 / 75 / 91 (n = 301) | 10 | 0 | | PASS | |
| | | | | | B3 | | 55 / 70 / 88 (n = 300) | 10 | 0 | | PASS | |
| | | | | | B4 | | 71 / 87 / 95 (n = 300) | 10 | 0 | | PASS | |
| | | | | | B5 | | 52 / 61 / 70 (n = 301) | 10 | 0 | | PASS | |
| | | | | | B6 | | 55 / 68 / 71 (n = 301) | 10 | 0 | | PASS | |
| | | | | | B7 | | 88 / 97 / 122 (n = 300) | 10 | 0 | | PASS | |
| | | | | | B8 | | 60 / 78 / 103 (n = 301) | 10 | 0 | | PASS | |
| | | | | | B9 | | 24 889 / 28 673 / 29 083 (n = 37; 263 arrivals dropped) | | 0 | | reported | |
| 2026-12-06 | **box** (verdict — `phase2-gate`, final query **with expired rows**) | `adc2ee2` (production, `main`) | 4 vCPU / 7.7 GB (5.2 GB available), no swap; 1-min load 0.02 at pre-check, 0.14 before load, 3.08 after | **10 000 live + 10 000 expired** (+1 000 draft, 500 withdrawn; `--seed=1`; seed 457 s); `search.js` sha256 `32dd7fa9…08032` = `main`'s | B1 | 50 / 59 ms | 49 / 61 / 70 ms (n = 300) | 10 arriving | 0 | 414 statements planned; slowest 108.8 ms (not attributed per scenario — most likely B7's trigram leg) | **PASS** | none |
| | | | | | B2 | 90 / 111 | 77 / 94 / 100 (n = 300) | 10 | 0 | | PASS | |
| | | | | | B3 | 76 / 97 | 71 / 91 / 108 (n = 300) | 10 | 0 | | PASS | |
| | | | | | B4 | 95 / 114 | 87 / 108 / 131 (n = 300) | 10 | 0 | | PASS | |
| | | | | | B5 | 76 / 93 | 71 / 85 / 98 (n = 300) | 10 | 0 | | PASS | |
| | | | | | B6 | 75 / 84 | 67 / 78 / 91 (n = 300) | 10 | 0 | | PASS | |
| | | | | | B7 | 144 / 172 | 133 / **152** / 164 (n = 301) | 10 | 0 | trigram leg matches 2 097–2 353 rows (1 091–1 233 on 11-25): the text table doubled | PASS | |
| | | | | | B8 | 88 / 111 | 77 / 95 / 113 (n = 300) | 10 | 0 | | PASS | |
| | | | | | B9 | 1 792 / 1 914 | 26 900 / 30 646 / 30 690 (n = 25; 273 arrivals dropped) | | 0 | | reported | |
| 2026-12-12 | **box** (verdict — `search-near` AC-24) | `1956b3e` (production, `main`; code = `7ec2f14`) | 4 vCPU (pre-check output not logged); 1-min load 0.16 before load, 3.19 after | **10 000 live + 10 000 expired** (+1 000 draft, 500 withdrawn; `--seed=1`; seed 386 s) | B1 | 46 / 50 ms | 45 / 53 / 80 ms (n = 300) | 10 arriving | 0 | slowest 84.3 ms (not attributed per scenario) | **PASS** | none |
| | | | | | B2 | 76 / 89 | 74 / 89 / 103 (n = 301) | 10 | 0 | | PASS | |
| | | | | | B3 | 65 / 81 | 64 / 79 / 99 (n = 301) | 10 | 0 | | PASS | |
| | | | | | B4 | 80 / 99 | 76 / 96 / 108 (n = 301) | 10 | 0 | | PASS | |
| | | | | | B5 | 66 / 73 | 63 / 73 / 89 (n = 300) | 10 | 0 | | PASS | |
| | | | | | B6 | 64 / 71 | 64 / 70 / 86 (n = 301) | 10 | 0 | | PASS | |
| | | | | | B7 | 69 / 133 | 71 / **133** / 164 (n = 301) | 10 | 0 | | PASS | |
| | | | | | B8 | 74 / 85 | 72 / 84 / 93 (n = 301) | 10 | 0 | | PASS | |
| | | | | | B9 | 1 660 / 1 700 | 25 730 / 29 140 / 29 460 (n = 33; 266 arrivals dropped) | | 0 | | reported | |
| | | | | | **B10** | 50 / 79 | 51 / **80** / 91 (n = 301) | 10 | 0 | Seq Scan `listing_listing`, all 21 500 rows: 25 km keeps 674 (20 826 removed), **250 km 3 177** (18 323), root + 50 km 1 767 (19 733) then hash-joined to the subtree | **PASS** | none |

Local iteration (2026-12-12) — `search-near` T12, **not a verdict** (dev box, 11 cores, prod kernel
without debug under `php -S`, one client): 5 000 live + 5 000 expired (+500 draft, 250 withdrawn;
`--seed=1`; seed 274 s), 8 538 of 10 750 rows located (79 %). Median-ish of 6 requests: B1 70 ms;
B10 near 25 km 67 ms (328 listings), **250 km 72 ms** (1 570), root + 50 km 95 ms (311). The 250 km
count is a **seq scan over all 10 750 rows, 9 180 removed by filter, 6.4 ms execution** — no index
needed at this size. The box run (AC-24) is the verdict.

Box findings (2026-12-12) — `search-near` AC-24, B10 on the box:

- **PASS.** `exit=0`; every B1–B8 and B10 load p95 is 53–133 ms against 200 ms, 0 failed, 100 %
  checks, **0 dropped arrivals**, 300–301 samples per gating window. Cleaned up: `pg_database` lists
  `postgres`, `muzbar`, `template1`, `template0` only.
- **B10 p95 80 ms.** The near clause is a **seq scan over the whole 21 500-row `listing_listing`**
  (expired rows included), as ADR-0040 D10 expected — recorded, not fixed (ADR-0026 d.3). The 250 km
  URL, the watch item, keeps 3 177 rows and is not the slow one. The latitude-band `ponytail:` stays
  unbuilt.
- **B1–B8 are 8–19 ms faster than 2026-12-06** (B7 152 → 133) on the same seed and volume, with the
  near clause now in the fragment (absent from these URLs). Run-to-run variance on a shared box; read
  it as "no regression", not as a gain.
- B9 unchanged in kind: 33 answered, 266 arrivals dropped, p95 29.1 s.
- **The explain pass's `ALTER DATABASE` heredoc hung at a `>` prompt** when pasted through
  `sudo -i -u muzbar-deploy` (the closing `SQL` line did not arrive alone). The runbook now pipes the
  statements with `printf`.

Box findings (2026-12-06) — `phase2-gate`, the final query with a year of expired history:

- **PASS.** `exit=0`; every B1–B8 load p95 is 61–152 ms against 200 ms, 0 failed, 100 % checks,
  **0 dropped arrivals**, 300–301 samples per gating window (read from `load.json`). Cleaned up:
  `pg_database` lists `postgres`, `muzbar`, `template1`, `template0` only.
- **10–55 ms more p95 than 2026-11-28, B7 most** — expired rows *plus* everything the final query added
  since `fedc5f8` (S-19's predicate, `search-ui`); one run cannot split the two. Against 2026-11-28: B1 +15,
  B2 +19, B3 +21, B4 +21, B5 +24, B6 +10, **B7 +55** (97 → 152), B8 +17 ms.
- **The expiry share.** Every listing scan reads all 21 500 rows and removes 11 500
  (`Rows Removed by Filter`: 31× + 10× + 10×) — **10 000 of them expired (87 %)**, 1 500 drafts and
  withdrawn. `search_listing_text` holds 21 500 rows of which 10 500 carry a live `expires_at`; it
  has no status or expiry column, so B6/B7's text seq scans (20×) read every expired row too.
- **Seq scans recorded (ADR-0026 d.3):** `listing_listing` (whole table — the status/expiry filter
  is not selective: half the rows are live), `search_listing_text` (B6/B7, as on 11-25: common seeded
  words, a bitmap would visit most pages), `catalog_category` (66 rows), `catalog_attribute` (148),
  `catalog_attribute_option` (11 469, the label join). **None on `listing_attribute_value`.**
- **Watch item — B7.** 48 ms of headroom. If p95 grows linearly with the text table (+55 ms per
  +10 000 rows here), the budget is reached at roughly **another 10 000 expired listings** — a rough
  extrapolation from one point, not a measurement. The upgrade is **not** S-19's partial index (it
  is on `listing_listing`; B7's cost is the text table): a live-only text table or retention for
  long-expired rows, its own slice, when a re-run with more history fails (ADR-0026 d.4).
- B9 unchanged in kind: 25 answered, 273 arrivals dropped, p95 30.6 s; the `/browse` limiter stays.

Box findings (2026-11-28): the 10 req/s re-run (ADR-0026 AC-10 as amended; `search-ui` AC-0):

- **PASS.** `exit=0`. Every B1–B8 p95 is 46–97 ms against 200 ms, with 0 failed requests and 100 %
  checks. **0 dropped arrivals** in every gating scenario. **Every gating threshold judged real
  samples** (300–301 per measured window, checked from `load.json`), so nothing passed vacuously.
- **Nothing queues at 10 req/s.** The load p95s sit at the 2026-11-25 one-client service p95s
  (40–102 ms), so the latency is the work itself.
- **B9 is unchanged and still the reason for the limiter.** 37 answered in its window, p95 28.7 s,
  263 arrivals dropped. It saturated the cores for its ~40 s (1-min load 3.47 at the end). The
  30/min per-IP `/browse` limit stays.
- **Cleaned up**: `muzbar_bench` dropped (`pg_database` no longer lists it), and the bench
  containers, volume, network and files removed.

Box findings (2026-11-25) — the verdict:

- **B1–B8 are CPU-bound (ADR-0026 d.5), not SQL-bound.** Each scenario reached ~85 % of what 4
  cores can serve at its service cost (B1: 91 req/s against 4 ÷ 38 ms ≈ 105; B7: 38 against 44);
  PostgreSQL and nginx share the cores. Little's law closes it: 50 ÷ 91 req/s ≈ 550 ms, B1's p50 was
  546 ms. Load average 0.22 before, 5.8 after. Meeting p95 < 200 ms with 50 closed-loop clients needs
  ~250 req/s — about 3× this box. No index can buy that: the slowest statement of any gating
  scenario executes in 57.5 ms, most in under 20.
- **The pool is not the lever here** (T11a): 12 children were 2 % slower than 5 (table above).
- **B9 is planner-bound, confirmed**: 91 % of a request is `bind`. Under load one B9 takes ~28 s.
  Plan D7 → a per-IP limiter on `/browse` (T11z).
- **Seq scans on `search_listing_text` (AC-11)** — B6 (exact text, 10×) and B7 (trigram, 10×), each
  reading all 11 500 rows and keeping ~1 100–1 200 (~10 %): every seeded model word is in about a
  tenth of the titles, so a bitmap over `idx_search_listing_text_document`/`_title` would visit most
  pages anyway. Chosen, not missing — the GIN indexes are used where a term is rare (12 scans of
  `_document`). **B7's trigram estimate vs actual**: 748–1 466 estimated against 1 091–1 233 actual
  (0.6–1.5×). Watch item: the trigram scan is 52 ms at 10 000 and grows with the table.
- No Seq Scan on `listing_attribute_value` anywhere: facet filters go through
  `idx_listing_attribute_value_option` (141×) and the pkey (559×). The other seq scans are on
  `catalog_category` (≤ 198 rows), `catalog_attribute` (148) and `catalog_attribute_option` (11 469;
  ≤ 1.5 ms — the facet label join).
- **Cleaned up (AC-14)**: `pg_database` lists `postgres`, `muzbar`, `template1`, `template0` only;
  bench containers, volume, network and files removed.
- The 50 000 run (Q8) was skipped: the verdict is CPU, which more rows only restate.

Local findings (2026-11-24), confirmed on the box except where noted:

- **B1–B8 are queueing-bound, not SQL-bound.** Load p95 ≈ 10–20 × service time with load average
  5.6 on 12 cores: 50 in flight against the stock `pm.max_children = 5` (measured: 5 children,
  ~40 MB RSS each). Little's law: 5 workers ÷ ~50 ms ≈ 100 req/s, so 50 clients wait ~500 ms.
  Plan D6 step 5 — the pool (T11a, Q6), never an index. **Box: not so** — on 4 cores the queue is the CPU's,
  and a bigger pool made it worse.
- **B9 is planner-bound.** `log_min_duration_statement` shows 1 511 ms in `bind` (pdo_pgsql's
  unnamed statements are planned at bind) against 18 ms of execution; latency grows superlinearly
  with selections (5 → 150 ms, 10 → 300 ms, 15 → 870 ms, 20 → 1.6 s). **`auto_explain` cannot see
  this** — its `duration` is execution only. Each of the 20 count statements carries up to 19
  `EXISTS` legs (`geqo_threshold` 12, collapse limits 8). One B9 request ≈ 1.5 s of PostgreSQL CPU:
  the input to the `/browse` rate-limit decision (Q7).
- **AC-8 bites:** against a migrated, unseeded `muzbar_bench` the service pass exits 99 (0 % "has
  results", category URLs 404).
- Seq scans in the plans are on `catalog_category` (the subtree recursion, a few dozen rows) and on
  `listing_listing` legs; one on `search_listing_text`. Per-scenario attribution is the box run's job.

## Public assets & analytics (`public-styles`)

### The first deploy of `public-styles` (owner, once)

Until this slice **production served no asset at all**: the image never ran `asset-map:compile`, so
`/assets/styles/coming-soon-*.css` and `app.js` were 404s since launch (ADR-0006 amendment 2026-11-26).
After the deploy:

1. The deploy smoke check already proved `/login`'s `public-*.css` is `200 text/css`. Open `/` and
   `/browse` and look: both should be styled.
2. **Q5 — the login overlay runs in prod for the first time.** Signed out, click **Sell Gear**: a
   dialog should open over the page (not a navigation to `/login`). Sign in through it and land on
   `/sell`. Press Esc on a fresh one: it closes.

### Analytics (Umami)

muzbar uses the **shared** Umami already on the box (ADR-0003). The snippet renders only when both
vars are set; either empty = off, and nothing fails.

1. In the Umami UI, add a website `muzbar.com`; copy its **website ID** (a UUID) and the instance's
   script URL (`https://<umami host>/script.js`).
2. In the box `.env`:
   ```
   UMAMI_SCRIPT_URL=https://<umami host>/script.js
   UMAMI_WEBSITE_ID=<uuid>
   ```
3. Recreate `app` (`env_file:` is read at container start; mind `MUZBAR_IMAGE`, see *Deploy*).
4. Check: `curl -s https://muzbar.com/login | grep -c data-website-id` → `1`. Then open the site in a
   browser and watch Umami's **Realtime** view count you. (Admin pages never carry the snippet —
   `AnalyticsSnippetTest` pins that; no need to check by hand.)

**It never renders on** admin pages, mail, or the token URLs (`/verify-email/…`, `/reset-password/…`,
which only redirect). Query strings are excluded (`data-exclude-search`). Adding custom events, a
second tracker or cookies re-opens the no-consent-banner reasoning in ADR-0003's amendment.

### Footguns

- **Never `asset-map:compile` in a dev checkout.** It writes `public/assets/`, which nginx then serves
  in preference to the dev asset server — dev shows yesterday's CSS until you delete the directory.
  The image build is the only place it runs.
- **The nginx asset volume keeps old hashed files** across deploys and grows slowly. Harmless; prune
  by recreating the volume if it ever matters.
- **A new page under `base.html.twig` that puts a token in its URL**, or a custom error page, starts
  being tracked. Empty its `analytics` block.

## Notification: search-alert mail (`search-alert-match`)

[ADR-0034](./adr/0034-search-alert-matching-enqueue-only-listener-one-fragment-one-notice-derived-unsubscribe.md).
Publishing a listing enqueues one `MatchSearchAlerts` on `async`; `messenger-worker` matches it
against every alert and queues one mail per member it newly tells. So **a stopped worker now delays
alerts as well as mail** — `jobs.messenger` already watches the queue they share.

**Deploy: migrate before or with the code.** Migration `Version20261204120000` creates
`notification_alert_notice` (the "already told" ledger, unmapped). Without it every match run fails
into `failed`; publishing itself is unaffected (the listener only enqueues).

```bash
# Was a member told about a listing? (ids only — map a subscriber_id with dbal:run-sql on identity_user)
make console cmd="dbal:run-sql 'SELECT subscriber_id, listing_id, noticed_at FROM notification_alert_notice ORDER BY noticed_at DESC LIMIT 20'"
# A match that kept failing (AlertsNotNotified, ids only) — after fixing the cause:
make console cmd="messenger:failed:show"
make console cmd="messenger:failed:retry"   # safe: members already told are skipped (N-11)
```

- **The `error` line "Could not enqueue search-alert matching"** (Sentry) names a `listing_id` and
  `seller_id` whose match never ran. There is no re-run command (ADR-0034, Q9); the listing is still
  on `/browse`. If it ever fires, that is the trigger to build `muzbar:notification:match-alerts`.
- **Rotating `APP_SECRET` kills every unsubscribe link already mailed** (the token is an HMAC under
  `kernel.secret`). Members can still cancel on `/alerts`. Rotate only when the secret is compromised,
  and expect a wave of 404s on `/unsubscribe/alert/…` in the access log.
- **`List-Unsubscribe` only counts for Gmail/Yahoo when the mail is DKIM-signed** — the relay's job.
  Seen at item 15's gate (2026-12-06): Resend's `d=notifications.muzbar.com` signature covers
  `List-Unsubscribe:List-Unsubscribe-Post` (its `h=` list), and Gmail and Yahoo both report `dkim=pass`
  (§*Mail deliverability (runbook)*, the log).

### Hand-check after deploy (owner, once)

1. Save an alert as member A for a search with a category; as member B publish a matching listing.
2. Within a worker poll the mail reaches A. Its raw source shows `List-Unsubscribe: <https://muzbar.com/unsubscribe/alert/…>`
   and `List-Unsubscribe-Post: List-Unsubscribe=One-Click`, no `Reply-To`, nothing about B.
3. Open the unsubscribe link: one button, the alert still on `/alerts`. Press it: gone.
4. `curl -s -o /dev/null -w '%{http_code}' -X POST '<the same link>'` with no cookie → `200`.

## Editorial: gear list import (`gear-reference`)

The reviewed CSV (`brand`, `model`, `action`) lives outside the repository. After the deploy, back the database
up, copy the file into the container, then run it (whole file or nothing; safe to repeat, it only adds):

```bash
docker compose cp gear-reference.csv app:/tmp/gear-reference.csv
docker compose exec -T app php bin/console muzbar:editorial:import-gear /tmp/gear-reference.csv --dry-run
docker compose exec -T app php bin/console muzbar:editorial:import-gear /tmp/gear-reference.csv
docker compose exec -T -u root app rm /tmp/gear-reference.csv
```

Then read `/admin/gear/unmatched`: Brand options with no gear brand, and root categories without a `brand` or
`model` attribute. A spreadsheet that treats `;` as a separator shifts cells: open the file with comma only.

**S3 (articles and listings): migrate before the code.** `Version20261225200000` adds `editorial_article.subjects`;
until it has run, every listing page that shows a Brand, every article page and `/admin/articles/…/edit` is a 500
(`/news` still works, so do not judge by it). A code rollback needs the migration's
`down()` too, or creating an article fails on the NOT NULL column; that discards the subjects. After the deploy: give
one article a subject in "About", then open it and a live listing of that brand; each should show the other.

## Directory: rooms (`directory-rooms-equipment`)

[ADR-0037](./adr/0037-rooms-parts-of-service-provider-inner-entity-jsonb-guarded-by-version.md).
A place's rooms are a `jsonb` column, `directory_service_provider.rooms`.

**Deploy: migrate before or with the code.** Migration `Version20261209194420` adds `rooms` with
`DEFAULT '[]'` (existing places get zero rooms) and drops the default. Code before the migration:
every Directory page 500s. Migration before the code: an old-code create fails `NOT NULL` for the
seconds until the container swap — accepted.

**Removing a currency from Directory's `Currency`, or tightening a room rule, is a data question
first.** Rooms hydrate through the value objects and fail loudly, so one stored room that no longer
parses takes its place's pages down. Check first:

```bash
make console cmd="dbal:run-sql \"SELECT id FROM directory_service_provider, jsonb_array_elements(rooms) r WHERE r->'rate'->>'currency' = 'XXX'\""
```

## Directory: map tiles (`directory-map`)

[ADR-0038](./adr/0038-directory-map-osm-raster-tiles-through-an-nginx-cache-places-is-the-component.md).
`/places`' map loads raster tiles from **`/tiles/{z}/{x}/{y}.png` on muzbar.com**. nginx fetches them
from `tile.openstreetmap.org`, caches them, and forwards **no** client header — OSMF sees the box's
IP, our User-Agent and `Referer: https://muzbar.com/`, never a visitor.

**Before the first deploy (owner, once):** add `TILE_PROXY_CONTACT=<a contact email>` to the box
`.env`. It goes into the User-Agent (`muzbar.com tile cache (+https://muzbar.com/; <contact>)`), which
OSMF's tile usage policy requires to be contactable. `deploy.yml` fails while it is empty. The confs
are envsubst templates: nginx renders `/etc/nginx/templates/default.conf.template` into
`conf.d/default.conf` at start, so a changed value needs `up -d --force-recreate nginx` (with
`MUZBAR_IMAGE` exported, see the deploy footguns).

**Cache:** `/var/cache/nginx/tiles` **inside the nginx container**, 1 GB max, entries kept 30 days
since last use, a 200 is fresh for 7 days, a 400/404 (OSM's answer to x/y beyond 2^z) for 1 hour,
stale served on upstream error/timeout/5xx. The key is the z/x/y captures only (a query string never
varies it), the location accepts GET/HEAD only, and the upstream certificate is verified. Recreating
the container empties it (it refills from what browsers ask for; never pre-seed — OSMF forbids bulk
fetching).

**Is it working?**

```bash
curl -sI https://muzbar.com/tiles/0/0/0.png | grep -iE '^(HTTP|content-type|x-cache-status)'
# 200, image/png, X-Cache-Status: HIT (MISS on the first fetch, STALE while upstream is failing)
curl -sI https://muzbar.com/tiles/20/0/0.png | head -1   # 404 — zoom 20+ is not proxied
curl -sI 'https://muzbar.com/tiles/0/0/0.png?r=1' | grep -i x-cache-status   # HIT — no cache bypass
curl -s -o /dev/null -w '%{http_code}\n' -X POST https://muzbar.com/tiles/0/0/0.png   # 403
```

**What a block looks like:** OSMF blocks by IP or User-Agent, answering 403/418/429 or a
"blocked" tile image. Every map goes grey where not cached, for every visitor at once; pins, cards
and the list keep working (the list is the feature). Check `docker compose logs nginx` for upstream
status and read <https://operations.osmfoundation.org/policies/tiles/>. **The exit is self-hosted
PMTiles** (ADR-0038 option C: an extract on a volume served with Range requests, plus
`protomaps-leaflet` or MapLibre GL) — a slice, not a hotfix.

**Scraping:** `/tiles` has no per-visitor rate limit (a `ponytail:` in the conf). If logs show one IP
pulling tiles in bulk, add Traefik's `rateLimit` middleware on `PathPrefix(`/tiles`)` (nginx cannot
key on the client IP: no realip, by design).

## Mail deliverability (runbook)

The Phase 2 **Spam-Filter Clearance** gate (PRD validation #3, `phase2-gate`): a renewal mail and an
alert mail, sent through the production relay, land in the **inbox** at Gmail and Yahoo
with SPF, DKIM and DMARC **aligned** on `muzbar.com`. Re-run after any relay, DNS or mail-template
change. Relay: **Resend over SMTP** ([ADR-0035](./adr/0035-transactional-mail-through-resend-over-smtp.md)).

**0. Record the sending side** (AC-15):

```bash
grep -E '^MAILER_(DSN|FROM)=' .env | sed 's/:[^:@]*@/:***@/'   # expect smtp://resend:***@smtp.resend.com:587, no-reply@notifications.muzbar.com
docker compose exec app printenv DEFAULT_URI                 # https://muzbar.com — the links in both mails
docker compose exec messenger-worker printenv DEFAULT_URI    # the worker renders the mail: this one matters
```

**1. DNS** (Namecheap, `dns1.registrar-servers.com`). The sending domain is the **subdomain
`notifications.muzbar.com`** (Resend → *Domains*, region EU): the Resend API key is scoped to it, so
`MAILER_FROM=no-reply@notifications.muzbar.com` — a `@muzbar.com` sender is refused (550). Records as
published 2026-12-06 (Resend's dashboard is the source of truth; Namecheap's *Host* field omits
`.muzbar.com`):

| Type | Name | Value |
|---|---|---|
| TXT | `resend._domainkey.notifications` | Resend's DKIM key (`p=…`) → `dkim=pass header.d=notifications.muzbar.com` |
| CNAME | `rsend.notifications` | `rsend-euw1.forge.rmta.net` — the Return-Path (`smtp.mailfrom`); SPF resolves through it |
| CNAME | `send.notifications` | `send.forge.rmta.net` |
| TXT | `_dmarc` | `v=DMARC1; p=none; sp=none; rua=mailto:<a DMARC report service address>` — covers the subdomain |

**`rua=` must be an address that may receive reports for `muzbar.com`.** muzbar.com has no MX, and an
address on another domain (`…@gmail.com`) needs that domain to publish an authorisation record, which
Gmail never will — reporters drop the reports. Use a free DMARC report service: today
**Postmark DMARC Digests** (`re+…@dmarc.postmarkapp.com`, weekly digest). An explicit
`_dmarc.notifications` is optional — Gmail and Yahoo walk to the parent; only checkers that do not
(mail-tester) read `dmarc=none` without it.

```bash
A=@dns1.registrar-servers.com
for q in "TXT resend._domainkey.notifications" "CNAME rsend.notifications" "CNAME send.notifications" "TXT _dmarc"; do set -- $q; echo "$2: $(dig +short $1 $2.muzbar.com $A)"; done
```

Wait for Resend to show **Verified**. Mail queued before then was refused at the relay and sits in
`failed`: `messenger:failed:show`, then `messenger:failed:retry` (**never prune `failed`**). Raise DMARC
to `quarantine` only after a clean month of reports (a follow-up — ADR-0010 amendment 2026-12-06, point 1).

**2. Inboxes** (AC-16): one **fresh** account each at Gmail and Yahoo (Outlook.com not tested — owner, 2026-12-06; the known
gap is Microsoft's filtering of new senders: add a fresh Outlook.com inbox to a later re-run) — never a trained or
whitelisted personal mailbox. Log them by provider, never by address, in git.

**3. One round** (AC-17) — two mails per inbox, four in all:

```bash
docker compose exec app php bin/console muzbar:ops:mail-check <inbox address>   # × 2; exit 2 = refused address, nothing queued
curl -s https://muzbar.com/health/ready | jq .jobs.messenger                     # due: 0, failed unchanged
```

The mails are the production ones (the adapters' own `compose()`), with fixed content and ids that
name nothing: the renewal link opens *Your listings*, the alert's unsubscribe link opens its one-button page
(the GET reads nothing) and pressing it answers **200** "done" while deleting nothing — the link is
validly signed for an alert id that never existed, and unsubscribe is idempotent. Both are expected; never press it
before the row is written. **The alert's "View the listing" link is a 404** (a fresh id): mail-tester deducts
0.5 for it; a real alert links a live listing. Kept on purpose (owner, 2026-12-06): the renewal mail, with no
dead link, was placed the same at Yahoo, and the command stays free of reads (AC-13).

**4. Read each mail from the receiving side** — placement first, then the raw source: Gmail *Show
original*, Outlook.com *View message source*, Yahoo *View raw message*. Copy `Authentication-Results`
(`spf=pass smtp.mailfrom=…@rsend.notifications.muzbar.com`, `dkim=pass header.d=notifications.muzbar.com`,
`dmarc=pass` — both align with `From:` under relaxed mode) and, at
Outlook, `X-MS-Exchange-Organization-SCL` if present. **Never move, star or mark a mail before its row
is written** — that trains the filter and the next round proves nothing.

**5. Round 2 ≥ 24 h later** (Q6). The gate is met when all 8 mails landed in the inbox (any tab)
with all three passes. A spam placement with all passes is reputation, not configuration: log it,
check mail-tester.com as a diagnostic, re-run after a day — repeated failure is a relay/warming
decision for the owner, not code. `dmarc=fail` / DKIM not aligned is DNS: fix the records, re-run.

### Mail deliverability: real-mail monitoring

The fresh-inbox rounds above were **waived by the owner on 2026-12-06** after round 1 (Gmail inbox,
Yahoo Spam with every check passing — the log). Deliverability is judged on real mail instead
(phase2-gate AC-22). Real mail shows authentication and reputation, **never placement**; the
per-provider verification rate is the placement proxy. Read weekly for the first month, then monthly:

| Signal | Where | Healthy | Act when |
|---|---|---|---|
| DMARC pass, unknown senders | Postmark DMARC digest (weekly mail) | ~100 % pass for `notifications.muzbar.com`; no source but Amazon SES | any fail or unknown source → DNS/relay, or someone spoofing the domain |
| Bounces, spam complaints | Resend → *Emails* / *Metrics* | bounce < 4 %, complaints < 0.08 % | above → stop and look (Resend suspends sending accounts past these) |
| Gmail spam rate, domain reputation | Google Postmaster Tools, domain `notifications.muzbar.com` (needs volume to show data) | spam rate < 0.1 %, reputation not *Low/Bad* | ≥ 0.3 % breaks Gmail's sender rules |
| Yahoo complaints | Yahoo Sender Hub (complaint feedback loop) | none | any → read the mail it names |
| **Placement proxy** | the query below | verified share similar across providers | one provider far below the others → its members' mail is in Spam: re-run `mail-check` to a fresh inbox there |

```bash
# Password sign-ups older than a day, verified share per email provider (counts only, no addresses).
# From 2026-12-07 only: every verification mail before then went to mailpit or carried a localhost link.
docker compose exec app php bin/console dbal:run-sql "SELECT split_part(email, '@', 2) AS provider, count(*) AS signups, round(100.0 * count(email_verified_at) / count(*)) AS verified_pct FROM identity_user WHERE oauth_identities = '[]'::jsonb AND registered_at >= '2026-12-07' AND registered_at < now() - interval '1 day' GROUP BY 1 ORDER BY 2 DESC"
```

`muzbar:ops:mail-check` stays as the tool for a one-off check (after a DNS or relay change, or when
the proxy points at a provider); the fresh-inbox procedure above is how to read it.

### Deliverability log

| Date | Round | Provider | Kind | Placement | spf / smtp.mailfrom | dkim / header.d | dmarc | Links ok | `failed` before/after | Gmail unsubscribe shown |
|---|---|---|---|---|---|---|---|---|---|---|
| 2026-12-06 17:43 UTC | **void** — box `.env` lacked `DEFAULT_URI`; owner's long-used inbox | Yahoo | alert | **spam** | pass · `rsend.notifications.muzbar.com` | pass · `notifications.muzbar.com` | pass (`p=none`) | **no** — `http://localhost:8080/…` | — | — |
| 2026-12-06 17:54 UTC | **void** — same `DEFAULT_URI` | Gmail (fresh) | renewal | inbox | pass · `rsend.notifications.muzbar.com` | pass · `notifications.muzbar.com` | pass | no (pre-fix) | — | — |
| 2026-12-06 18:09 UTC | diagnostic — after `DEFAULT_URI=https://muzbar.com`; owner's long-used inbox (not AC-16) | Yahoo | renewal | inbox | pass · `rsend.notifications.muzbar.com` | pass · `notifications.muzbar.com` | pass | yes | — | — |
| 2026-12-06 18:09 UTC | diagnostic — as above | Yahoo | alert | inbox | (not recorded) | (not recorded) | (not recorded) | yes | — | — |
| 2026-12-06 18:42 UTC | **1** — **NOT MET** (Yahoo 0/2) | Gmail (fresh) | renewal | inbox | pass · `rsend.notifications.muzbar.com` | pass · `notifications.muzbar.com` | pass (`p=none`) | yes | 0 / 0 | — |
| | 1 | Gmail (fresh) | alert | inbox | pass · `rsend.notifications.muzbar.com` | pass · `notifications.muzbar.com` | pass (`p=none`) | yes — `List-Unsubscribe: <https://muzbar.com/…>` + One-Click | 0 / 0 | (not recorded) |
| | 1 | Yahoo (fresh) | renewal | **spam** | (not pasted) | (not pasted) | (not pasted) | yes | 0 / 0 | — |
| | 1 | Yahoo (fresh) | alert | **spam** | pass · `rsend.notifications.muzbar.com` | pass · `notifications.muzbar.com` | pass (`p=none`) | yes — `List-Unsubscribe: <https://muzbar.com/…>` + One-Click | 0 / 0 | — |

Findings 2026-12-06 (before round 1):

- **Prod had mailed through `mailpit:1025` and with `http://localhost:8080` links since launch** — the
  box `.env` lacked `MAILER_DSN` and `DEFAULT_URI`, so the image's `src/.env` dev defaults applied.
  Every verification and reset mail before today either sat in `failed` or carried dead links.
  `deploy.yml` now fails on either (CLAUDE.md footgun).
- **The Resend key is scoped to `notifications.muzbar.com`**, so `MAILER_FROM=no-reply@notifications.muzbar.com`
  (a `muzbar.com` sender was a 550). Return-Path is `rsend.notifications.muzbar.com`. Both align with
  the `From:` domain; DMARC falls back to `_dmarc.muzbar.com`.
- **The same Yahoo inbox moved alert mail from Spam to Inbox once the links were `https://muzbar.com/`**
  — one sample, an untrained-for-muzbar but personal inbox: suggestive, not proof. The counted rounds
  use a fresh Yahoo account.
- A Gmail address with `_` bounced (Gmail forbids it) and Resend then **suppressed** it: a typo'd
  inbox costs a suppression-list entry, not just one mail.
- **Round 1 (18:42) is not met: a fresh Yahoo inbox filed both mails as Spam with every check passing
  and aligned** and the links correct — so not configuration. Candidates: reputation (a domain a few
  hours old, Resend's shared SES IPs, a mailbox with no history) and content (`mail-check`'s alert
  links a listing id that exists nowhere — a 404 a link-following filter may score; `no-reply@`; a
  short body). **The renewal mail has no dead link** (its one link, `/sell/drafts`, is a real route)
  **and Yahoo filed it as Spam too**, so the 404 cannot be the whole story — reputation leads.
  **mail-tester.com (2026-12-06): 9.5/10** — SPF pass, DKIM pass (`notifications.muzbar.com`, 1024-bit),
  the only deduction the alert's 404 listing link (`mail-check`'s fake id; a real alert links a live
  listing). It also showed **`_dmarc.muzbar.com` = `v=DMARC1; p=none;` — no `rua=`**, so no reports
  were being collected. **Fixed the same day** — at the authoritative server (AC-15):
  `dig +short TXT _dmarc.muzbar.com @dns1.registrar-servers.com` →
  `"v=DMARC1; p=none; pct=100; rua=mailto:re+…@dmarc.postmarkapp.com; sp=none; aspf=r;"`;
  `resend._domainkey.notifications` TXT `p=MIGf…`; `rsend.notifications` → `rsend-euw1.forge.rmta.net`;
  `send.notifications` → `send.forge.rmta.net`. An explicit `_dmarc.notifications.muzbar.com` was
  **not** added (optional: `sp=none` on the parent governs it; only checkers that do not walk to the
  parent, like mail-tester, read `dmarc=none`). Content is
  clean → the Yahoo result is reputation: warm up, then re-run with a fresh Yahoo inbox. Gmail placed both in the inbox.

## Secrets & configuration

- `.env` is **not** committed; `.env.example` is. Prod secrets live in `.env` on the box (or Docker
  secrets), never in the image or git.
- Symfony reads config via parameters/DI, never `getenv()` scattered in code.
- muzbar's Postgres serves the app only — no extra databases to provision (Umami has its own on its
  own stack). The public layout needs the shared Umami site ID / script URL as config.

## Backups & recovery

- **`make db.dump`** → custom-format `pg_dump -Fc --no-owner --no-privileges` into `backups/`
  (portable, parallel-restorable), same pattern as samolit.
- **`make media.dump`** → `backups/media_<timestamp>.tar`, the uploaded pictures (no gzip: WebP does
  not compress). **Database first, then media, straight after**; see *Media (runbook)*. A database
  dump without its media archive is not a backup.
- Schedule a daily dump (cron on the host or a Scheduler task) with off-box copy (rsync/object store).
  **This is now coupled to a data-retention decision and is no longer only an availability concern.**
  As of `identity-challenge-pruning` the system deletes rows on a schedule (7 days / 30 days after
  expiry), and a dump is the only thing standing behind a window that turns out too short. Decide the
  dump schedule and those windows together — see *Challenge pruning (runbook)*.
- **Rehearse restore** at least once before launch and after any schema-mutation milestone — an
  untested backup is a rumour, not a backup.

### Restore rehearsal (runbook)

The Phase 1 gate's second half (`phase1-gate`, AC-15/AC-16). It restores a fresh prod dump into a
**scratch database on prod's own Postgres**, proves the copy is complete and is the schema the
deployed code expects, then drops it. **Prod's database is only ever read** (`pg_dump`); the only
restore target is `muzbar_restore_rehearsal`. Never point `pg_restore -d` at anything else.

Run on the box, in `~/muzbar.com`, as the deploy user. Plain `docker compose` works there because
`deploy.yml` writes `MUZBAR_IMAGE` into the box `.env`; if it complains about building, first
`export MUZBAR_IMAGE=$(docker compose ps -q app | xargs docker inspect --format '{{.Config.Image}}')`.
No Makefile needed.

```bash
# 0. Disk: a second copy of the database lands on the same volume. Note both numbers.
df -h /var/lib/docker
docker compose exec -T postgres sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Atc "SELECT pg_size_pretty(pg_database_size(current_database()))"'

# 1. Dump — the exact command line of `make db.dump`.
mkdir -p backups
DUMP=backups/muzbar_$(date +%Y%m%d_%H%M%S).dump
time docker compose exec -T postgres sh -c 'pg_dump -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Fc --no-owner --no-privileges' > "$DUMP"
ls -lh "$DUMP"
# 1b. The pictures, straight after — the command line of `make media.dump`.
MEDIA=backups/media_$(date +%Y%m%d_%H%M%S).tar
docker compose exec -T app tar -C /srv/media -cf - . > "$MEDIA"; echo "exit $?"
ls -lh "$MEDIA"

# 2. The scratch database. Fails if it already exists — run step 6 first, then retry.
docker compose exec -T postgres sh -c 'createdb -U "$POSTGRES_USER" muzbar_restore_rehearsal'

# 3. Restore into the SCRATCH database only. Expect "exit 0" on the last line.
time docker compose exec -T postgres sh -c 'pg_restore -U "$POSTGRES_USER" -d muzbar_restore_rehearsal --no-owner --no-privileges --exit-on-error' < "$DUMP"; echo "exit $?"

# 4. Exact per-table row counts in both databases, then diff. Empty diff = complete
#    (it also covers the unmapped tables `schema_filter` hides from Doctrine).
COUNTS="SELECT table_name, (xpath('/row/c/text()', query_to_xml(format('SELECT count(*) AS c FROM public.%I', table_name), false, true, '')))[1]::text FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE' ORDER BY 1"
docker compose exec -T postgres sh -c "psql -U \"\$POSTGRES_USER\" -d \"\$POSTGRES_DB\" -At -c \"$COUNTS\"" > /tmp/counts_prod.txt
docker compose exec -T postgres sh -c "psql -U \"\$POSTGRES_USER\" -d muzbar_restore_rehearsal -At -c \"$COUNTS\"" > /tmp/counts_restored.txt
diff /tmp/counts_prod.txt /tmp/counts_restored.txt && echo "counts identical"; cat /tmp/counts_restored.txt

# 5. The restored schema is the one the deployed code expects. DATABASE_URL is rewritten
#    inside the container, so no password is typed. Each line first prints the database it will
#    check and REFUSES (exit 2) if the rewrite did not happen, because a silent no-op would check
#    prod and pass. Expect "checking muzbar_restore_rehearsal" and "exit 0", twice.
SCRATCH='URL=$(printf %s "$DATABASE_URL" | sed -E "s#^([^/]*//[^/]*/)[^/?]*#\1muzbar_restore_rehearsal#"); case "$URL" in *//*/muzbar_restore_rehearsal|*//*/muzbar_restore_rehearsal\?*) echo "checking muzbar_restore_rehearsal" ;; *) echo "DATABASE_URL rewrite failed; refusing" >&2; exit 2 ;; esac; export DATABASE_URL="$URL";'
docker compose exec -T app sh -c "$SCRATCH php bin/console doctrine:migrations:up-to-date"; echo "exit $?"
docker compose exec -T app sh -c "$SCRATCH php bin/console doctrine:schema:validate --skip-mapping"; echo "exit $?"

# 5b. Every picture the restored database names has both files in the archive. Expect "PASSED".
#     A failed psql or tar, or no picture at all, is "FAILED": then nothing was proven.
#     Nothing is unpacked over production.
docker compose exec -T postgres sh -c "psql -U \"\$POSTGRES_USER\" -d muzbar_restore_rehearsal -Atc \"SELECT 'articles/' || (header_image->>'key') FROM editorial_article WHERE header_image IS NOT NULL UNION ALL SELECT 'listings/' || (p->>'key') FROM listing_listing, jsonb_array_elements(photos) p UNION ALL SELECT 'places/' || (p->>'key') FROM directory_service_provider, jsonb_array_elements(photos) p\"" > /tmp/media_keys.txt; keys_exit=$?
expected=$(docker compose exec -T postgres sh -c "psql -U \"\$POSTGRES_USER\" -d muzbar_restore_rehearsal -Atc \"SELECT (SELECT count(*) FROM editorial_article WHERE header_image IS NOT NULL) + (SELECT coalesce(sum(jsonb_array_length(photos)), 0) FROM listing_listing) + (SELECT coalesce(sum(jsonb_array_length(photos)), 0) FROM directory_service_provider)\"")
tar -tf "$MEDIA" > /tmp/media_files.txt; tar_exit=$?
missing=0; while read -r k; do for s in large thumb; do grep -qxF "./$k-$s.webp" /tmp/media_files.txt || { echo "MISSING $k-$s"; missing=$((missing+1)); }; done; done < /tmp/media_keys.txt
keys=$(wc -l < /tmp/media_keys.txt); echo "psql exit $keys_exit, tar exit $tar_exit, keys $keys of ${expected:-unknown}, missing $missing"
if [ "$keys_exit" = 0 ] && [ "$tar_exit" = 0 ] && [ "$missing" = 0 ] && [ "$keys" -gt 0 ] && [ "$keys" = "$expected" ]; then echo PASSED; else echo FAILED; fi

# 6. Drop the scratch database (safe to run on its own after any failure), and confirm.
docker compose exec -T postgres sh -c 'dropdb -U "$POSTGRES_USER" --if-exists muzbar_restore_rehearsal'
docker compose exec -T postgres sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB" -Atc "SELECT datname FROM pg_database ORDER BY 1"'
```

Keep the dump and the media archive (they are a real backup now); copy both off the box if you can.

- **`pg_restore` errors or a non-zero exit** → the rehearsal **failed**. Paste the output into the
  log, do not tick the gate, open a fix (dump flags, roles, extensions). Prod is untouched.
- **A count differs** → explain it by a write after the dump (e.g. a new `prelaunch_signup` row);
  an unexplained difference fails the rehearsal.
- **Not enough disk** → stop, record `df`, copy the dump off-box and restore there instead. Never
  restore over prod to save space.
- **Step 5's `up-to-date` fails** → the dump predates a migration the running image has, or the
  restore dropped `doctrine_migration_versions` — check the counts for that table first.

> **Note — there is no pre-deploy dump today.** [cicd.md](./cicd.md) *Rollback* says "restore from
> the pre-deploy `make db.dump`", but `deploy.yml` takes none. This rehearsal proves a dump
> restores; it does not make one exist before a deploy. Until the daily-dump to-do above lands, run
> step 1 by hand before any deploy that carries a migration.

#### Rehearsal log

One entry per run: date · dump file and size · dump duration · `pg_restore` exit status and
duration · count diff (empty, or each difference explained) · `migrations:up-to-date` exit ·
`schema:validate --skip-mapping` exit · step 5b's `keys N, missing 0` · scratch database dropped
(step 6 no longer lists it).

- **2026-11-22 (17:11–17:17 UTC), on the box, by the owner — PASSED.** Dump
  `backups/muzbar_20261122_171105.dump`, **21K**, dumped in **0.23 s**. `pg_restore` into
  `muzbar_restore_rehearsal`: **exit 0**, **0.18 s**. Count diff **empty** ("counts identical"):
  `catalog_attribute` 0, `catalog_attribute_option` 0, `catalog_category` 2,
  `doctrine_migration_versions` 13, `identity_email_verification_request` 0,
  `identity_password_reset_request` 0, `identity_user` 1, `listing_attribute_value` 0,
  `listing_listing` 0, `messenger_messages` 0, `prelaunch_signup` 16.
  `doctrine:migrations:up-to-date` **exit 0** ("Up-to-date! No migrations to execute");
  `doctrine:schema:validate --skip-mapping` **exit 0** ("in sync"). Scratch database dropped: step 6
  lists `postgres`, `template0`, `template1` only.
  *What it proves and does not:* the dump is complete and restorable by the same Postgres major, and
  the restored schema (all 13 migrations, through `listing-schema-drift`) is the one the deployed image
  expects. Prod holds almost no catalog or listing data yet, so it proves little about restoring
  **volume** — re-run after Phase 2 has real listings. *(Step 5 was hardened after this run, at
  `/verify`: its rewrite needed a `?` in `DATABASE_URL` and would silently have checked prod
  without one. This run's URL had one — the up-to-date check ran against the scratch database.)* Both console commands also print Doctrine DBAL
  `deprecation` INFO lines to stderr in prod; harmless noise, not a failure.

## Media (runbook)

Uploaded pictures ([ADR-0046](./adr/0046-images-files-in-a-volume-behind-a-port-per-context-processed-by-gd-in-the-request.md)):
WebP files in the named volume `media`, at `/srv/media` in `app` and `messenger-worker` (rw) and in
`nginx` (ro), served at `/media/`. Originals are not kept. `docker compose down -v` deletes the
pictures along with the database. `deploy-probe.webp` at the top of the volume is `deploy.yml`'s
and stays.

### Backup

In this order, the second straight after the first:

```bash
make db.dump       # first
make media.dump    # second -> backups/media_<timestamp>.tar
# On the box, without make:
docker compose exec -T app tar -C /srv/media -cf - . > backups/media_$(date +%Y%m%d_%H%M%S).tar
```

A picture added between the two is only an orphan; the other order would give a row without its
file. A picture *removed* in between is the remaining (rare) gap. The off-box copy is still the open
item in *Backups & recovery*.

### Restore

This overwrites the live database. Set `DUMP` and `MEDIA` to the pair taken together.

```bash
# 1. Stop the worker: the sweep must not meet a half-restored database.
docker compose stop messenger-worker
# 2. The database.
docker compose exec -T postgres sh -c 'pg_restore -U "$POSTGRES_USER" -d "$POSTGRES_DB" --clean --if-exists --no-owner --no-privileges --exit-on-error' < "$DUMP"; echo "exit $?"
# 3. The pictures (tar keeps mtime, which the sweep's 7 days are counted from).
docker compose exec -T app tar -C /srv/media -xpf - < "$MEDIA"; echo "exit $?"
# 4. Check. Expect `missing 0`; deletes nothing.
docker compose exec -T app php bin/console muzbar:media:sweep --dry-run
# 5. Only then.
docker compose start messenger-worker
```

`missing 0` says nothing about the pictures inside article texts: no row names them. Compare their number in the archive with
the volume; the two must be equal (after a restore over an existing volume, the volume may have more):

```bash
tar -tf "$MEDIA" | grep -c 'article-body/.*\.webp$'
docker compose exec -T app sh -c 'ls /srv/media/article-body | grep -c "\.webp$"'
```

Rehearse with step 5b of *Restore rehearsal (runbook)*.

### The sweep

`muzbar:media:sweep [--dry-run]` runs daily at **03:41 UTC** from Symfony Scheduler inside
`messenger-worker`. It deletes files older than **7 days** that nothing refers to, and reports kept,
deleted and **missing** (referenced, not on disk) per directory. On any doubt (an owner's list
cannot be read, or is empty while its directory has files due) it **deletes nothing**, exits
non-zero and reaches Sentry as `critical`. A day the worker is down is skipped, which is harmless.

```bash
make console cmd="muzbar:media:sweep --dry-run"    # report only
```

**`article-body` is never swept** (M-6, ADR-0046 amendment of 2026-12-26), so it is not in the report either. To delete one
picture by hand, take it out of **every** article's text first, then remove its two files. The key is the 32 characters in its
URL. This is final, and browsers that have seen it may keep a copy (`immutable`). The query below finds the key only as the
server writes it: a key typed with HTML entities (`&#97;` for `a`) still shows the picture and is not found.

```bash
KEY=…   # 32 characters, 0-9 and a-f
echo "SELECT id, kind, slug FROM editorial_article WHERE text LIKE '%$KEY%'" \
  | docker compose exec -T postgres sh -c 'psql -U "$POSTGRES_USER" -d "$POSTGRES_DB"'   # expect no rows
docker compose exec -T app rm -v "/srv/media/article-body/$KEY-large.webp" "/srv/media/article-body/$KEY-thumb.webp"
```

### Disk monitor (owner, once)

Pictures share the disk with PostgreSQL; a full disk stops both. `/health/ready` reports
`"disk":{"low":…,"used_percent":…}` (`low` from 90 %, or when it cannot be read) and the status code
never depends on it, so add a keyword monitor on `"disk":{"low":true`.

**2026-12-26: 85 % used**, before listing and place photos. Estimate (not measured): ~0.4 MB per photo, so ~2 MB per full listing and ~4 MB per full place, and
every media archive kept on the box doubles it. Record both numbers at each deploy that touches pictures:

```bash
df -h /; docker compose exec -T app du -sh /srv/media; ls -lh backups/
```

### Deploying place photos (owner, once)

1. Listing photos (`listing-photos`) go first, or together with this: an image from `main` carries both, with their open checks.
2. Make room: do not deploy above 85 % used. Back up the database, then the pictures (*Backup*, above).
3. **Migrate before or with the code** (`Version20261226170000`): without the column every Directory page is a 500. The
   previous image runs on the new schema. Rolling the *migration* back drops every reference to the files.
4. Add a photo to a real place **and keep it**: while no place has a photo, one old orphan in `places/` stops the whole sweep.
5. `muzbar:media:sweep --dry-run` must list `places`. Record the disk figures above.

### Slow uploads and Traefik (owner, once)

A 10 MB photo at 1 Mbit/s takes about 80 s. Traefik may stop reading a request earlier (recent versions default to 60 s; check
the version on the box). The test needs no account: without a session the application answers a redirect to `/login`, which
proves the whole body went through the proxy. Use any 10 MB file:

```bash
head -c 10000000 /dev/urandom > /tmp/slow.bin
curl -s -o /dev/null -w '%{http_code} after %{time_total}s\n' --limit-rate 125k \
  -F 'listing_photo_form[file]=@/tmp/slow.bin' https://muzbar.com/sell/drafts/00000000-0000-7000-8000-000000000000/photos
```

`302` after about 80 s is a pass. An error at about 60 s means Traefik cut it: set
`entryPoints.websecure.transport.respondingTimeouts.readTimeout` to `180s` in its static configuration and restart it. It is
shared with samolit.com, so that site restarts its proxy too.

## Monitoring & observability

- **Umami** for product analytics — the **shared instance already running on the VDS**, not a muzbar
  container. Register muzbar as a website in it and embed the tracking snippet in the public layout.
  Directly feeds the PRD's Form-Completion-Rate and Time-to-Publish metrics and the MRR-vs-cost goal.
- **Sentry** (hosted, EU region) for error tracking — **live as of 2026-11-13 once a DSN is set**
  ([ADR-0013](./adr/0013-error-tracking-hosted-sentry-one-capture-path.md)). One capture path: every Monolog record at `error` or above becomes one event,
  scrubbed in `before_send`. It closes the silent-by-design paths (swallowed listener exceptions,
  the `failed` transport). It does **not** see crash loops or pre-boot failures — see
  *Sentry (runbook)*.
- Structured application logs to `storage/logs`, mounted out of the container.
- Uptime ping against `/health/ready` — **keyword** monitors on `"messenger":{"stale":true` (see *The external monitor* above) and `"renewal_reminders":{"stale":true` (see *Listing: renewal reminders*) and `"disk":{"low":true` (see *Media (runbook)*), plus non-200.

## Environments

- **prod:** `main` deployed to the VDS.
- **staging on one box:** a lightweight option is a `staging.muzbar.com` Traefik route running the
  same images with a separate database/volume set — decide in Phase 0. Until then, the dev stack on
  the host is the pre-prod check, and CI is the real gate.
- **test:** `APP_ENV=test` against a **dedicated database** (e.g. `muzbar_test`), **never** the dev
  database. **Invariant: tests never touch the dev or prod DB.** Same Postgres container as dev, a
  separate database — Doctrine appends a `_test` suffix in the test env so mis-pointing is structurally
  impossible. `dama/doctrine-test-bundle` wraps each test in a transaction that rolls back at teardown,
  so no data persists. Env in `.env.test` (committed) + `.env.test.local` (gitignored). `make test`
  targets this; **CI** uses a throwaway Postgres service, so it is isolated by construction. Phase 0
  provisions this DB (`doctrine:database:create --env=test` + `migrate --env=test`).

## Deploy

See [cicd.md](./cicd.md). Shape: build image in CI → push to registry (GHCR) → SSH to the box → pull
+ `docker compose up -d` + run migrations. Zero-downtime is not a launch requirement; a few seconds of
restart is acceptable for a solo marketplace at this stage.

Provisioning the least-privilege access that deploy relies on — the repo-scoped GitHub deploy key and
the caged `muzbar-deploy` VDS user (scoped to `/home/muzbar-deploy/muzbar.com`, on the shared system
Docker + Traefik) — is a step-by-step runbook in [access-setup.md](./access-setup.md).

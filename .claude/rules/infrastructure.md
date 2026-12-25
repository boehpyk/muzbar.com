---
paths:
  - "docker/**"
  - "docker-compose*.yml"
  - ".env.example"
  - "Makefile"
  - ".github/workflows/**"
  - "docs/infrastructure.md"
  - "src/config/**"
  - "src/.env*"
  - "src/src/Infrastructure/Shared/Observability/**"
  - "src/src/Infrastructure/Http/**"
  - "src/src/Infrastructure/Scheduling/**"
  - "src/src/Infrastructure/**/Console/**"
  - "src/src/Infrastructure/**/Mail/**"
  - "src/src/Infrastructure/**/EventListener/**"
---

# Docker, env, nginx, logging, mail queue, Sentry, deploy

- **A dedicated Monolog channel is not enough on its own.** `prod` and `test` route through a
  `fingers_crossed` handler that buffers anything below ERROR and discards it, so an INFO line on a
  new channel is silently dropped unless the channel gets its **own** handler *and* is excluded from
  `main`. The `pruning` channel does both. Verified empirically: without them a green run wrote zero
  bytes to stderr.

**Async mail** ([ADR-0010](../../docs/adr/0010-event-delivery-and-transactional-mail.md)): `SendEmailMessage`
is routed to a Doctrine-backed `async` transport drained by the **`messenger-worker`** Compose
service. Nothing is delivered while that container is down. **`/health/ready` reports it in the body only**
(`jobs.messenger.stale`: oldest due mail > 600 s or unreadable) — the status stays 200, so only an
external keyword monitor on `"messenger":{"stale":true` turns it into an alert (never a bare
`"stale":true` — `challenge_pruning.stale` is true until its cron exists). **Changing `queue_name`,
`table_name` or `redeliver_timeout` in `messenger.yaml` must change `HealthController::
messengerStatus()`'s predicate too** — nothing else fails; `MessengerQueueHealthTest` writes through
the real transports. **Never prune `failed`** — its rows are the undelivered mail. Under
`APP_ENV=test` the same message is routed to `sync` so `MailerAssertionsTrait` works without a
worker.

- Traefik must be pinned to its network: `--providers.docker.network=traefik`.
- Never expose Redis/Postgres with a public `ports:` mapping — Docker bypasses UFW. Bind admin/data
  ports to `127.0.0.1` only. A pre-commit hook flags violations.
- **The `media` volume holds uploaded pictures** (ADR-0046, `media` rules): rw in `app` and `messenger-worker`, ro in
  `nginx`. `/health/ready` reports `disk` (`low` from 90 %) and never gates on it; key order is contract for the monitor.
- Use **named** volumes only; anonymous Postgres volumes remember stale passwords.
- Give Redis a password and a stable network alias.
- Health checks probe Postgres + Redis — never `return 'ok'`.
- **`env_file:` outranks the image's `ENV`, so the root `.env` decides `APP_ENV` on a real box** — the
  Dockerfile's `ENV APP_ENV=prod` cannot protect you. `.env.example` therefore defaults to
  `APP_ENV=prod` (the safe value), and `docker-compose.dev.yml` pins `APP_ENV: dev` in `environment:`
  (which outranks `env_file:`) so dev-ness follows the override file you load rather than a value
  someone remembered to change. Verified empirically, not assumed.
  **It already bit:** until 2026-11-13 the box `.env` said `APP_ENV=production`. Symfony treats that
  as an unknown env, so it turned **debug on** (public `x-debug-exception` headers and debug error
  pages) and applied **no `when@prod` block** — no `trusted_proxies`, so rate limiters were one
  global bucket and `isSecure()` was false. Every test, gate and health check stayed green; it
  surfaced only as Sentry tagging events `production`. `deploy.yml`'s smoke check now fails if a
  404 carries `x-debug-exception`. The value is exactly `prod` — never `production`.
- The container writes into the live-mounted `./src` **as root**, so directories it creates (e.g.
  `src/translations/`) become un-manageable by host git and can block a `git pull`. Chown to `1000:1000`
  when it happens; a `user:` mapping in the dev override would fix it at the source.
- **Two dev containers sharing one live-mounted `var/cache/` corrupts it.** `app` and
  `messenger-worker` both bind `./src`, and Symfony warms the cache into a hash-named directory
  before swapping it in — so two processes warming concurrently (which is what happens the first
  time each serves a request after a code change) can leave one holding a container hash whose
  service files the other already replaced. It presents as
  `require(var/cache/dev/ContainerXXXX/getSomeService.php): Failed to open stream` on **every**
  route including the error controller, from an application that is correct and a suite that is
  green. `docker-compose.dev.yml` gives the worker an anonymous volume over `var/cache`. Prod is
  unaffected — no bind mount, so each container already has its own `var/`.
- **PHP scans `conf.d` alphabetically and last-write-wins, so an override file must sort *after* what
  it overrides — and `-` (0x2D) sorts before `.` (0x2E).** `zz-app-dev.ini` therefore loaded *before*
  `zz-app.ini` and every key both files set was silently reverted to the production value. The
  casualty was `opcache.validate_timestamps`: dev ran with it **Off** against a live-mounted `./src`,
  so edited code kept serving the previous version until the container was restarted. **Manual
  verification then exercises code that is not on disk — in both directions**: during slice 3's
  `/verify` it produced one false "the fix isn't working" (the code was already correct) and one
  false pass. `make test` is immune (`opcache.enable_cli = 0`, fresh process per run), which is
  exactly what made it dangerous — the automated gate stayed honest while hand-checks lied. Fixed
  2026-07-30 by installing the dev overrides as `zzz-app-dev.ini`. **When a hand-check contradicts a
  green suite, suspect the runtime before the code.**
- **`DEFAULT_URI` decides every absolute URL built outside an HTTP request** — the Messenger worker
  and every console command. Left at the skeleton's `http://localhost`, every link in every outgoing
  mail points somewhere unreachable, and **no functional test catches it**, because a test runs
  inside a simulated request where the fallback never fires. Set it per environment.
  **It bit on 2026-12-06:** the box `.env` lacked both `DEFAULT_URI` and `MAILER_DSN`, so prod mailed
  `http://localhost:8080` links through `mailpit:1025` from launch until `phase2-gate`. `deploy.yml` now
  fails unless both containers see `DEFAULT_URI=https://muzbar.com`, a non-dev `MAILER_DSN` and a
  `MAILER_FROM` from the box `.env`.
- **`getClientIp()` is the proxy's address until `framework.trusted_proxies` says otherwise** — so a
  rate limiter keyed on it is one global bucket, not one per visitor. Behind Traefik → nginx →
  php-fpm this made both limiters site-wide: five resend POSTs per hour from *anyone* would 429
  *everyone*. No test can catch it — `KernelBrowser` synthesises `REMOTE_ADDR=127.0.0.1`, a value
  that never occurs in production. Configured in `config/packages/framework.yaml`; dev and test
  deliberately disable trust, because dev publishes nginx straight to `127.0.0.1:8080` with no proxy
  in front, and trusting `X-Forwarded-For` there would let anyone reaching that port forge their own
  client IP.
- **Symfony owns client-IP/scheme/host reconstruction — nginx must NOT run `ngx_http_realip_module`.**
  `set_real_ip_from`/`real_ip_header` rewrite `$remote_addr`, which is what `fastcgi_params` passes as
  `REMOTE_ADDR`. Symfony then compares a *public* IP against the private-range trust list,
  `isFromTrustedProxy()` returns false, and `X-Forwarded-Proto`/`-Host` are never read — so
  `getClientIp()` comes out right by accident while `isSecure()` and `getSchemeAndHttpHost()` stay
  wrong, silently un-meeting the precondition `csrf.yaml` depends on. nginx logs the header directly
  (`xff=$http_x_forwarded_for`) instead. Two trust layers that each look right in isolation is the
  trap.
- **`private_ranges` cannot be passed through `%env()%`.** FrameworkBundle special-cases the keyword
  in a `beforeNormalization()` that runs at *compile* time, over the raw value — which is the
  unresolved placeholder. `.env.example` therefore spells the full `IpUtils::PRIVATE_SUBNETS` CIDR
  list out literally. Do not "simplify" it back.
- **A bare `%env(FOO)%` in config makes `FOO` a boot-time dependency of every kernel — including the
  worker, console commands, CI, and `docker build`.** A missing var is `EnvNotFoundException`, not a
  fallback. This took `messenger-worker` down while `make check` stayed green (it only `exec`s into
  `app`) and `/health/ready` stayed 200 (it probes Postgres and Redis, not queue depth). Use
  `%env(default::FOO)%` for optional infrastructure vars — then still set the var everywhere,
  because the fallback converts a loud outage into a silent misconfiguration. **When you add a
  required input to the boot path, enumerate every context that boots, not every context that serves
  traffic.**
- **A Monolog *channel* decides which logger service writes a record; it decides nothing about
  whether any handler keeps it.** Under `prod` and `test` the top-level handler is `fingers_crossed`
  with `action_level: error`, which buffers everything below ERROR and **throws the buffer away**
  unless an error follows. So a new channel's INFO line — the one thing a healthy background job ever
  emits — is silently discarded in exactly the environment it exists for, while `debug:container`
  cheerfully shows the channel wired up. The prod `console` handler is not a fallback either:
  `ConsoleHandler` emits WARNING and above at normal verbosity, and cron runs at normal verbosity.
  Fixed for `pruning` by giving it a **dedicated handler** *and* excluding it from `main` in both
  environments. **Verified by removing them and re-running**: a green run wrote **zero bytes** to
  stderr and exited 0. When you add a channel for a job whose failure mode is silence, prove a record
  reaches a handler rather than assuming the channel is the work.
- **Never put `SENTRY_RELEASE` in the box `.env`.** `env_file:` outranks the image's `ENV`, so it
  would pin every release to one value and Sentry could not tell a regression from an old bug.
  The release is the git SHA baked in at build; only `SENTRY_DSN` belongs in `.env`.
- **A failed request in prod flushes the `fingers_crossed` buffer — including framework debug lines.**
  The `request` channel's "Matched route" record carries `request_uri`, so on a Google callback that
  ends in an `error` (provider down, 5xx) the callback's `code` and `state` reach stderr, and
  `doctrine` records carry SQL parameters (emails). Not Sentry — that path is scrubbed — only the
  box's container log. The code is single-use and already spent, so this is accepted for now; it is
  a pre-existing property of every route, surfaced (not introduced) by this slice's log scan.

**Error tracking** ([ADR-0013](../../docs/adr/0013-error-tracking-hosted-sentry-one-capture-path.md); runbook in [docs/infrastructure.md](../../docs/infrastructure.md)
§*Sentry (runbook)*):

- **Anything logged at `error` or above leaves the box, on any channel, after scrubbing. The
  scrubber (`SentryEventScrubber`, `before_send`) is the second line, not the first** — code must
  still never log an address, token or secret.
- One capture path: the Monolog `Sentry\Monolog\Handler`. The bundle's error/Messenger listeners
  stay **off** (duplicate events, two places to get privacy wrong). Don't add a `captureException()`.
- Log context arrives at **`extra['monolog.context']`**, not the event's top level — assert and
  scrub there. Retries (`warning`) are never reported; exhausted failures (`critical`) are.
- Tests read events from `RecordingSentryTransport`; the DSN in `.env.test` is `.invalid` so nothing
  can send. Prove a Sentry test bites by removing the handler or rule and watching it fail.

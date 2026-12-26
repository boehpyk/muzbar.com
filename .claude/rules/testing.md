---
paths:
  - "src/tests/**"
  - "src/phpunit.dist.xml"
  - ".github/workflows/**"
---

# Tests

- **Two more Redis keys survive DAMA** — `identity:challenge_pruning:lock` and `:last_run`. Use the
  `ClearsPruningState` trait; `ClearsRateLimiters` cannot help, because these are raw Predis keys
  rather than entries in the `cache.rate_limiter` pool. A leftover **lock** is the dangerous one: the
  command then does nothing, logs `skipped: lock_held` and **exits 0**, so a test asserting a
  successful run passes against a run that never happened.
- **`QueryRecordingStatement` records bound values** (`uninstallWithValues()`): DBAL 4's PDO driver
  binds every value through `bindValue()` with 1-based positions. The EXPLAIN replays the adapter's
  own statements with them — no production code is shaped for the test.
- **A `createClient(['debug' => false])` test keeps a stale container.** Without debug the kernel
  never checks freshness, so after a constructor change it reuses `var/cache/test` and every request
  is a 500 (`ArgumentCountError`). `cache:clear --env=test`. CI builds fresh, so only a dev box sees it.
- **Tests:** Domain gets pure unit tests (no kernel boot); Application/Infrastructure get integration
  tests against a real database (DAMA transactional rollback). Tests run with `APP_ENV=test` against a
  **dedicated test database** (`muzbar_test`) — **never** the dev DB. Descriptive test names. No
  assertions that cannot fail. **Never put work inside `assert()`** — CI's PHP has
  `zend.assertions=-1`, which skips the whole expression, so `\assert(1 === preg_match(…, $m))` never
  fills `$m` there while the dev container (assertions on) stays green. It reached a PR once
  (`SellTest::detailFieldIds()`). Use `if (…) { self::fail(…); }`, which also narrows for PHPStan
  (`assertSame` does not). To reproduce CI locally: `php -d zend.assertions=-1 vendor/bin/phpunit`.
  Build aggregates via a Foundry factory that goes through the aggregate's
  own named constructor (`instantiateWith()`), never around it.
  **DAMA rolls back Postgres, not Redis** — anything cached survives between tests and must be
  cleared in `setUp()` via the `ClearsRateLimiters` trait. The `cache.rate_limiter` pool now backs
  **four** limiters (`login_throttling`, `verification_email_resend`, `password_reset_request` and
  `password_reset_submit`) — plus `launch_signup` on the coming-soon stub — so a test driving `/login`, `/verify-email/resend`, `/forgot-password`
  or either reset route needs it. The cheap proof that you got it right is to **run `make test`
  twice in a row** — a second run that fails is the classic symptom.
  **Redis state is no longer only rate limiters.** `identity-challenge-pruning` added two keys —
  `identity:challenge_pruning:lock` and `identity:challenge_pruning:last_run` — written straight
  through `Predis\ClientInterface` with no pool and no namespace, so `ClearsRateLimiters`'
  `$pool->clear()` **cannot see them**. Use the separate `ClearsPruningState` trait in any test that
  runs the prune command or reads `/health/ready`'s `jobs` section. A leftover heartbeat makes a
  staleness assertion depend on file order; a leftover **lock** is worse, because the command then
  does nothing, logs `skipped: lock_held` and **exits 0** — a test asserting a successful run passes
  against a run that never happened.
  **The session is load-bearing in a functional test now**, because the reset flow stashes its token
  there. Test sessions use `session.storage.factory.mock_file`, which persists across requests within
  **one** `KernelBrowser` — so a test that creates a second client, or reboots the kernel, silently
  loses the flow. Keep a reset scenario inside one client.
  **A repository fetched once in `setUp()` serves entities from Doctrine's identity map**, so a read
  taken after an HTTP-driven mutation can hand back the pre-request object rather than the committed
  row. Fetch a fresh repository from the container immediately before any assertion that must reflect
  a request that just finished.
  **`CategoryTreeLock` under DAMA: the xact advisory lock is held until the *test* ends**, because
  DAMA's outer transaction never commits. Probe it from a second, non-DAMA connection **inside** the
  work closure — a probe after `exclusively()` returns reads "held" even if the adapter took no lock.
  **`NoDdlTest` is ADR-0004's invariant as a test** — it drives every attribute handler and compares
  `public`'s columns and indexes before and after (PostgreSQL DDL is transactional, so a stray
  `ALTER TABLE` is visible inside DAMA). A new schema-writing handler belongs in it.
  **Changing a signed-in user's roles logs them out on their next request** (Symfony compares the
  refreshed user's roles) — grant `ROLE_ADMIN` *before* logging the test client in.
- **Swapping an adapter inside a test needs two things, and each fails silently alone.** Target the
  **concrete class's** service id, never the port alias — Symfony's `ResolveReferencesToAliasesPass`
  rewrites alias references to their target at *compile* time, so a handler's constructor is already
  wired to the adapter's id before the test runs. And call `$client->disableReboot()` first, because
  `KernelBrowser` reboots the kernel before every request and discards container overrides.
- **A test encodes what the code *should* do — never what it was observed doing.** A test written by
  running the code and recording the answer has no source of truth independent of the code, so it can
  never disagree with it. Slice 2 shipped one: it asserted a 404 that directly contradicted an
  approved AC, with a confident message documenting the bug as the design, and stayed green for two
  commits. **When an AC and the implementation disagree, fix one of them on purpose and say which
  won** — do not write the test that ratifies the accident. Where two responses must be
  indistinguishable, assert them against *each other* live, not against two copies of a literal that
  can drift apart while both stay green.
- **A comment or docblock claiming coverage the assertion cannot deliver is the same defect one level
  up.** If a test's docblock names a regression class, verify it actually fails on that regression —
  twice this slice a docblock named a failure mode that was structurally invisible to its assertion.
  The same goes for a commit message or a ticked task: `catalog-schema-inheritance` claimed a
  context-isolation scan that was a 0-byte file. **Deptrac enforces layers, not contexts** —
  cross-context isolation is `CatalogIsolationTest` (copy it for a new context), which also asserts it
  scanned more than zero files so a wrong path cannot pass vacuously.
- **`make test filter=` breaks on a regex containing `|`** — the Makefile passes `--filter=$(filter)`
  unquoted, so the shell reads the pipe. For an alternation run phpunit directly:
  `docker compose -f docker-compose.yml -f docker-compose.dev.yml exec -T -e APP_ENV=test app php vendor/bin/phpunit --filter='A|B'`.
- **Test-env 404 debug pages embed the test's own call trace**, so a GET and a POST 404 never match
  byte-for-byte. "Indistinguishable" assertions compare like with like, after normalising ids and
  dump ids (`SellTest`).
- **The isolation scans strip PHP comments first** — a Domain docblock names `listing_attribute_value`.
  A new scan that greps raw source flags documentation as a dependency.
- **POST 404 parity must normalise CSRF tokens too** — the test-env debug 404 embeds the request's
  `_token`, so `ReadsListingPages::normalised()` strips tokens, ids and dump ids. Bob's *valid* token
  for Ann's listing is minted through the real CSRF token manager (`mintToken()`), or the test
  proves the 403, not the 404. "Identical body" signed-in vs anonymous compares `article.listing`
  (the layout nav differs).
- **Two test runs at once share one Redis** — each `setUp()` clears the limiter pool, so a parallel
  run (a reviewer agent's, say) turns 429s into 303s. Never run suites concurrently; rerun alone.
- **Fixtures are relative to the real now** (`ListingFactory::defaultPublishedAt()`, `yesterdayAt()`);
  a fixed calendar date in a published fixture goes dark 30 days later with no code change. A raw
  `INSERT` of a published row must set `expires_at`.
- **`MovableClock::install()` before anything resolves `SystemClock`** (right after `disableReboot()`
  / `bootKernel()`), or the swap is silently ignored.
- **A fourth Redis key DAMA does not roll back:** `listing:renewal_reminders:last_run` (no TTL, no
  lock). Tests that run the command or read `jobs.renewal_reminders` use `ClearsRenewalReminderState`
  in `setUp()` and `tearDown()`.
- **`QueryRecordingStatement` sees prepared statements only** — a parameterless `executeStatement()`
  goes through `PDO::exec` and is invisible to "GETs write nothing" scans (found by mutation (r)).
- **A bad-CSRF 403 is logged at `request.ERROR`** (Symfony's `ErrorListener`, app-wide); Sentry drops
  it as a 4xx. A "refusals are silent" test must exclude it.
- **A 429 (like a bad-CSRF 403) still writes Symfony's own `request.ERROR` line** — Sentry drops it as
  a 4xx. A "refusals are silent" test allows exactly that one framework record (`PlacesIndexTest`).
- **DAMA does not roll back files.** Tests that store pictures use `ClearsMediaDir` in `setUp()` and `tearDown()`
  (`var/media-test/`), and build theirs with `BuildsImages`. While that directory is missing, `disk` on `/health/ready`
  reads `low: true, used_percent: null`.
- **Tests run as root, so `chmod` does not make a file undeletable** — put a non-empty directory at its path instead.
- **CI's PHP has the stock 2 MB upload limit**, so uploads in functional tests stay small. 25 MP cases are a hand check
  through FPM: PHPUnit's process proves nothing about `memory_limit` there.

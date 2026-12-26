---
paths:
  - "bench/**"
  - "docker-compose.bench.yml"
  - "src/src/Infrastructure/Shared/Benchmark/**"
  - "src/src/Infrastructure/Search/**"
  - "docker/php/**"
---

# The search benchmark

**The benchmark** ([ADR-0026](../../docs/adr/0026-search-latency-proven-on-a-seeded-benchmark-database-on-the-box.md);
runbook docs/infrastructure.md §*Search: latency benchmark*):

- **Never seed or bench `muzbar`.** The seeder refuses any database not named `*_bench`/`*_test<n>`
  and a non-empty one; `app-bench`'s `DATABASE_URL` is hard-wired to `muzbar_bench`. **Never
  `$B down`** with the bench override (it stops production) and never a bare `docker compose up`
  while `MUZBAR_IMAGE` is exported (it moves production to that image). Drop `muzbar_bench` after.
- **Seed only through `app-bench` (prod, debug off)** — under a debug kernel Doctrine's
  `BacktraceDebugDataHolder` keeps every statement and runs out of memory.
- **`auto_explain` is set per database and its duration is execution only.** Planning is invisible
  to it, and pdo_pgsql plans unnamed statements at **bind** — so a page with many `EXISTS` legs can
  look fast in every plan and still take 1.5 s. Measure with `log_min_duration_statement = 0`.
  `auto_explain` needs a superuser; `ALTER DATABASE muzbar_bench … RESET ALL` before the load pass.
- **Service time first.** Load p95 ≫ 1-client p95 is a queue, not a query. On the 4-core box the
  queue is the CPU: the stock `pm.max_children = 5` already saturates it, and 12 children were
  slower. Don't "fix" the pool without re-measuring on more cores.
- **Three seeded listings in four have 1–5 photos**, from hashes of the seed and row, never `mt_rand`. The rows name no files.
- **`/browse` is rate-limited** (`browse`, 30/min per IP, `BROWSE_RATE_LIMIT`). The test env and
  `app-bench` raise it to 1 000 000 — the suite and k6 are each one IP. A test that wants the 429
  exhausts the bucket through `limiter.browse` (`BrowseRateLimitTest`), with `ClearsRateLimiters`.

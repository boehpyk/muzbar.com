# Task List: ops-queue-age-readiness

> Ordered, small tasks. Each is reviewable in < 5 minutes and is one commit on
> `feature/ops-queue-age-readiness`. Run `make check` before each commit. Check off as you go.

**Status:** Approved 2026-11-29 — owner took every lean (Q1–Q5).

**Rules for the whole slice:**
- **Nothing under `src/src/Domain` or `src/src/Application` changes** (plan D1). No port, no VO.
- `jobs.messenger` is **reported, never gated**: `$ready` stays computed from `$checks` only (D3).
- No env var, no migration, no new index (D4, D6). No log line from the endpoint (D5).
- Test rows go **through the real transports**, never raw `INSERT`s (pins table/queue names).

## Decisions & prerequisites
- [x] **T0:** `/adr` → dated **ADR-0010 amendment** (plan D2–D4, D7, D8; carry-over 4 decided) + a
      one-line cross-reference in ADR-0012. No code.

## Domain
- (none — plan D1)

## Application
- (none — plan D1)

## Infrastructure
- [x] **T1:** `HealthController`: `MESSENGER_STALE_AFTER_SECONDS = 600` (docblock with D4's
      reasoning), `messengerStatus()` (one statement, UTC parse, stale-by-default, one `try/catch`),
      wired into `jobs` after `challenge_pruning`; rewrite the "WHAT THIS DELIBERATELY DOES NOT DO"
      paragraph. Comments on the four literals naming their source.
- [x] **T2:** `messenger.yaml`: the coupling comment beside `async`/`failed` (plan, *Config*).
- [x] **T3:** `deploy.yml`: the D8 crash-loop check after the image loop; correct the SIGTERM comment.
- [x] **T4:** `docker-compose.yml`: worker comment — watched consequence answered.

## Tests (qa)
- [x] **T5:** `src/tests/Functional/Http/MessengerQueueHealthTest.php` — AC-1…AC-14.
- [x] **T6:** Run mutations AC-18 (a)–(m); record which test bit each in the commit message.
- [x] **T7:** Hand-check AC-15 in the dev stack (fail + pass outputs for the PR).

## Docs
- [x] **T8:** infrastructure.md — footgun #7 row, *Health checks*, queue runbook (`jq .jobs.messenger`,
      reading `stale`/`due`/`failed`, `failed` triage: show → retry / remove, the external monitor and
      its exact keyword), the post-deploy hand-check log.
- [x] **T9:** roadmap (item 9 done; carry-over 2 remainder and carry-over 4 closed), CLAUDE.md status
      + any new footgun, FORboehpyk.md (the slice's story: why a health check that can't fail the
      health check is still the fix, and why `available_at` not `created_at`).

## Verify
- [ ] **T10:** `/verify` → reviewer PASS, AC-1…AC-18 checked, docs updated. After deploy: configure
      the external monitor (Q1) and do the stop-the-worker hand-check on the box.

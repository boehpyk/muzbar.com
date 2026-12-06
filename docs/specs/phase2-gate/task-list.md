# Task List: phase2-gate

> Ordered, small tasks. Each should be reviewable in < 5 minutes and is one commit on
> `feature/phase2-gate`. Run `make check` before each commit. Check off as you go.

**Status:** Draft — awaiting owner approval (Q1–Q7).

**Rules for the whole slice:**
- **No change to `src/src/Domain/`, `src/src/Application/`, `src/migrations/`, `src/config/`,
  `PostgresSearch` (except T16's comment), `/browse`'s templates, `bench/search.js` or `docker-compose.bench.yml`.** The
  final query is measured as it ships. Production code is limited to the seeder option, the two
  `compose()` extractions and the mail-check command.
- **No tuning in this slice.** A failing gating scenario stops the gate (failure contract).
- The seeder stays SQL-free and writes only through handlers; the global clock is restored in
  `finally`.
- No work inside `assert()` (CI runs `zend.assertions=-1`); use `if (…) { self::fail(…); }`.
- No test inbox address in git, ever — providers only.
- **Owner tasks are marked (owner)** and are not done by an agent.

## Domain / Application

- (none — plan §Domain, §Application: no change)

## Infrastructure — PR 1 (symfony-dev)

- [x] **T0: ADR-0035 + Constitution §3** — record Resend as the relay over SMTP (plan D7); edit §3's
      transactional-email row; `.env.example`'s `MAILER_DSN` comment shows the Resend DSN shape.
- [x] **T1: Seeder `--expired`** — option + validation (AC-4); `seedExpired()` after
      `seedListings()`: per listing `Clock::set(new MockClock(...))`, draft + publish through the
      existing handlers, not added to `$published` (plan D2, D3); previous global clock restored in
      `finally`; summary line with live/expired; docblock + call-site comment (why the global clock).
- [x] **T2: Extract `RenewalRemindersForListing::compose()`** — pure move; `send()` calls it;
      docblock names the mail check as its only other caller (plan D5). `RenewalReminderMailTest` and
      `RemindRenewalsCommandTest` green, unmodified (AC-14).
- [x] **T3: Extract `SubscribersForNotification::compose()`** — same, headers included;
      `AlertMailTest` and `AlertMatchTest` green, unmodified (AC-14).
- [x] **T4: `muzbar:ops:mail-check <address>`** — `Infrastructure/Shared/Observability/MailCheckCommand.php`
      (plan D5): `Email::fromString()` → exit 2 on refusal; compose both with the fixed content;
      `MailerInterface::send()` × 2; one output line; no logger, no repository.

## Tests (qa)

- [x] **T5: `SeedSearchBenchmarkTest` — expired** — AC-1, AC-2 (savepoint), AC-3 (`--listings=60
      --expired=60`), AC-4, AC-5 (success and "not empty" exits). Group seeds as the file already does.
- [x] **T6: `MailCheckCommandTest`** — AC-11, AC-12, AC-13 (row counts + constructor reflection).
- [x] **T7: Bite proof** — AC-20 (a)–(h) one at a time, record red/green in the commit message;
      if (a) survives, add the direct B8 assertion and amend AC-3 ("the test won, on purpose").
- [x] **T8: CI parity** — `php -d zend.assertions=-1 vendor/bin/phpunit` once; `make test` twice in
      a row.

## Runbooks — PR 1 (devops)

- [x] **T9: Benchmark runbook** (`docs/infrastructure.md` §*Search: latency benchmark*) — step 2
      seeds `--listings=10000 --expired=10000 --seed=1`; the `messenger_messages` sentence and
      "never `messenger:consume` in `app-bench`" (plan §Data); step 1 logs the sha256 of the box's
      `bench/search.js` against `main`'s; the explain pass gains the expiry-share `grep` (`"Rows
      Removed by Filter"` on `listing_listing`) and the `search_listing_text` row counts.
- [x] **T10: Deliverability runbook** — new §*Mail deliverability (runbook)* (plan D6): facts to
      record (Q3, `DEFAULT_URI` in both containers), DNS records + `dig` checks, fresh-inbox rules,
      the per-round commands, where each provider shows raw headers, "never train before recording",
      the inert links, and an empty *Deliverability log* table (date, round, provider, kind,
      placement, spf/smtp.mailfrom, dkim/header.d, dmarc, links ok, `failed` before/after, Gmail
      unsubscribe shown). §*Notification: search-alert mail*'s "proved at item 15's gate" links to it.

## Verify — PR 1

- [x] **T11: `/verify`** → reviewer PASS, AC-1…AC-5 and AC-11…AC-14, AC-20 checked; PR 1 merged
      and **deployed** (owner approves the deploy gate). Record the deployed SHA.

## The gates (owner, on the box and at the registrar)

- [x] **T12 (owner, day 0 — no dependency on PR 1):** add `muzbar.com` in Resend and publish its records
      (DKIM `resend._domainkey` TXT, `send` MX + SPF TXT) and `_dmarc` (Q5); wait for Resend to show
      *Verified*; then `messenger:failed:show` on the box and `messenger:failed:retry` the refused
      account mail; verify with `dig`; create the three fresh inboxes (AC-15, AC-16).
- [x] **T13 (owner):** confirm `DEFAULT_URI=https://muzbar.com` in `app` **and** `messenger-worker`;
      `jobs.messenger` reads `stale: false`, `due: 0`.
- [x] **T14 (owner): the latency gate** — runbook end to end on the deployed SHA: pre-checks,
      seed, `ANALYZE`, service, explain, `RESET ALL`, load, clean up (AC-6…AC-10). Fill the results
      log. A FAIL stops here → failure contract.
- [~] **T15 (owner): the deliverability gate** — *waived by the owner 2026-12-06 after round 1 (spec §D, AC-22)* — round 1, record every row; round 2 ≥ 24 h later
      (AC-17…AC-19). A spam placement → failure contract; do not train the inbox.

## Docs — PR 2

- [x] **T16: S-19 comment** — `PostgresSearch`'s `ponytail:` gets the
      measured expiry share (T14) and "a failing scenario (ADR-0026 d.4)" as the trigger. Comment only.
- [x] **T17: Record the gates** — ADR-0026, ADR-0010 amendments and ADR-0031 note (plan D7); results
      and deliverability logs filled; roadmap: item 15 ticked, *Gate — Search Latency Benchmark* and
      *Gate — Spam-Filter Clearance* marked **MET** with dates (only if AC-9 and AC-18 hold);
      CLAUDE.md status; FORboehpyk.md chapter (AC-21). PR 2 → merge.

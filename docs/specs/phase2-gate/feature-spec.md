# Feature Spec: phase2-gate

> The *what & why*. Disposable: it dies once the feature ships and its behaviour lives in tests +
> code. Make it **executable** (measurable, enumerated), not pretty. Must not contradict the
> [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `phase2-gate` — Phase 2 item 15: the roadmap's two Phase 2 gates as one **proof
  slice**, like `phase1-gate`. **Gate — Search Latency Benchmark** (PRD validation #1): re-run
  `search-benchmark`'s box procedure on the final query, with **expired rows seeded**. **Gate —
  Spam-Filter Clearance** (PRD validation #3): a renewal mail and an alert mail, sent through the
  production relay, land in the inbox at Gmail and Yahoo with SPF/DKIM/DMARC aligned (Outlook.com dropped by the
  owner 2026-12-06 — AC-16).
- **Bounded context(s):** **none opened.** The slice drives `Search` (`/browse`, unchanged), `Listing`
  (the renewal mail's adapter, `RenewalRemindersForListing`) and `Notification` (the alert mail's
  adapter, `SubscribersForNotification`) as they are. Its only production code is **operator
  tooling in Infrastructure**: one option on the benchmark seeder and one ops command (plan D2, D5).
- **Aggregates / invariants touched:** none changed. Exercised: `Listing` L-29/L-30 (an expired
  listing is `published` with `expires_at` in the past — made by publishing it *in the past*, through
  the handlers). No new value object, event, port, table or migration.
- **Related PRD items:** *Suggested validations* #1 (search latency) and #3 (spam-filter clearance);
  §8 metric (sub-200 ms); weak spot "Third-Party SMTP Dependency"; Constitution §7 (budget row), §8
  (external SMTP relay).
- **Governing ADRs:** [ADR-0026](../../adr/0026-search-latency-proven-on-a-seeded-benchmark-database-on-the-box.md)
  (the procedure, the evidence rule, the tuning order; as amended 2026-11-25: **10 req/s arriving**),
  [ADR-0031](../../adr/0031-listing-expiry-a-predicate-on-a-stored-instant-renew-rechecks-like-publish.md)
  (*"item 15's benchmark should seed expired rows"*; the S-19 `ponytail:`),
  [ADR-0010](../../adr/0010-event-delivery-and-transactional-mail.md) (async mail through the worker),
  [ADR-0032](../../adr/0032-renewal-reminders-on-scheduler-a-claim-then-mail-in-one-transaction.md)
  (the renewal mail's shape: one "Your listings" link, no token),
  [ADR-0034](../../adr/0034-search-alert-matching-enqueue-only-listener-one-fragment-one-notice-derived-unsubscribe.md)
  (the alert mail's `List-Unsubscribe` one-click — *"proved at item 15's gate"*),
  [ADR-0013](../../adr/0013-error-tracking-hosted-sentry-one-capture-path.md) d.7 (the
  `sentry-check` precedent for an operator's proof command).
- **Status:** Done 2026-12-06 — latency gate **MET**; deliverability gate **waived** (owner). PR 1 passed `/verify` 2026-12-06
- **Date:** 2026-12-04

## Open questions for the owner (the spec is written to the recommendation)

| # | Question | Recommendation |
|---|---|---|
| **Q1** | **How does a *real* renewal mail and alert mail reach the test inboxes?** (a) **`muzbar:ops:mail-check <address>`** — queues the two mails, composed by the production adapters' own code with fixed, realistic content, through the production mailer config, `async` queue, worker and relay; persists nothing, shows nothing publicly, mails only the address typed. (b) **The full production path with test accounts**: register test members, save alerts, publish a test listing (alert in minutes), wait 27 days for a listing's reminder — at least one public test listing on prod for 27 days, and any real member whose alert matches it is mailed too. (c) Symfony's `mailer:test` — proves authentication only, not the two mails. | **(a)** (plan D5). Filters judge the bytes and the path that carries them; (a) sends the same bytes on the same path. What it skips — the selection and the claim — is what the suite already proves and no filter ever sees. It is instant, repeatable after any relay or DNS change (the `sentry-check` precedent), and it fabricates nothing anyone else can see. (b) costs a month and a public fake listing; (c) cannot answer the question. |
| **Q2** | **How many expired rows?** | **10 000 expired beside the 10 000 live (1:1)** — about two months of a 10 000-listing market where half the sellers renew. It doubles `listing_listing` and `search_listing_text`, which is what decides the result: the text seq scans (B6/B7, the slowest statements on 2026-11-25) read every row, expired included (plan Risk 1). 30 000 (3:1) is the stress alternative; one run is enough, and the explain pass gives the slope for the watch item. |
| **Q3** | **What is on the box today?** Which relay is `MAILER_DSN`, is `muzbar.com` domain-authenticated there (DKIM `d=muzbar.com`, custom Return-Path), and which DNS records exist? The repo records none of it (`.env.example` holds a placeholder). | **Answered (owner, 2026-12-04): Resend; `muzbar.com` not yet authenticated there; DNS has A records only.** So: (1) Resend is not one of Constitution §3's named relays (Postmark/SendGrid) → **new ADR-0035** + a one-row Constitution §3 edit (plan D7, T0). Over plain SMTP (`smtp://resend:<api-key>@smtp.resend.com:587`) — no new Composer package. (2) Resend refuses a `From` on an unverified domain, so **prod mail is probably failing today** (verification/reset mail in `failed`) — T12 checks `messenger:failed:show` and retries after the domain verifies. (3) T12 publishes Resend's records: DKIM TXT `resend._domainkey`, the `send` subdomain's MX + SPF TXT (Resend's Return-Path), `_dmarc`. |
| **Q4** | **Must SPF be aligned too, or is DMARC through aligned DKIM enough?** DMARC passes with either. | **Both aligned** — the roadmap says "SPF/DKIM/DMARC aligned". `mailer.yaml` already sets the envelope sender to `MAILER_FROM`, so SPF aligns if the relay honours it or offers a custom Return-Path domain (a CNAME). If the relay cannot, record it and accept DKIM-only alignment by amending this AC — say which. **With Resend (Q3) this holds by default:** its Return-Path is `send.muzbar.com`, which aligns under DMARC's default relaxed SPF mode. |
| **Q5** | **DMARC policy for the gate?** | **`p=none` with `rua=` to an address you read** — enough for Gmail's and Yahoo's sender rules and for the gate; raising it to `quarantine` after a clean month of reports is a follow-up, recorded in the ADR-0010 amendment, not this slice. |
| **Q6** | **One round of mail, or two?** PRD #3 says "reliably". | **Two rounds, ≥ 24 h apart** (8 mails; 12 before Outlook.com was dropped, AC-16). Costs one command per inbox per round; a single placement can be luck. |
| **Q7** | **Delivery order.** ADR-0026 d.2 measures the **deployed** image, and the mail check must run in the deployed `app`. | **Two PRs:** (1) the tooling (seeder option, mail check, runbooks) → `/verify` → merge → deploy; (2) after both gates are run on the box, the results (logs, ADR amendments, roadmap **MET**). The gate is ticked only by (2). |

> **What this slice teaches, beyond the feature.**
>
> 1. **A re-run is a confirmation only if what changed is named.** Since the 2026-11-28 PASS,
>    exactly one thing changed in `/browse`'s SQL — `l.expires_at >= :now` in the one fragment
>    (plan D1). And that PASS ran image `fedc5f8`, which **predates `search-ui`**: the final page has
>    never been measured. A gate is the moment to say so, not to assume it.
> 2. **History is load.** Expired listings stay `published` forever (ADR-0031), and the text table
>    holds them too, so the slowest scans grow with time even when the live catalogue does not. The
>    benchmark seeds that history; it does not "fix" it unless a scenario fails (ADR-0026 d.4).
> 3. **Lawful data in the past.** An expired listing is one that was published more than 30 days ago.
>    The seeder makes it exactly that way — through the same handlers, with the clock moved back —
>    instead of writing an `expires_at` no seller could produce.
> 4. **A filter judges bytes, not intentions.** Deliverability is proved by the mail that the
>    production code composes, on the path production uses, read back from the receiving side's own
>    `Authentication-Results`. A test inbox that has been trained ("not spam") proves nothing.

---

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Final query** | The statements `/browse` runs at this slice's deployed SHA, for an anonymous visitor: the one fragment (`PostgresSearch::matching()`) with S-19's `l.expires_at >= :now`, its total, hits and counts. | `hit()` (the worker's alert match — not a page, not benchmarked); the public listing page. |
| **Live listing** | `Published` and `now ≤ expires_at` (L-30). Seeded by `--listings`. | "published" alone. |
| **Expired listing** | `Published` with `expires_at < now`: still `Published` for every write rule, invisible to every public read. Seeded by `--expired`, by publishing it 31–365 days in the past. | A withdrawn listing; a draft. |
| **Gating scenario** | B1–B8 of `search-benchmark` (ADR-0026 d.1); B9 is reported, never gating. | — |
| **Pass** (service / explain / load) | ADR-0026 d.4's three runs: 1 client (cost), `auto_explain` (plans), 10 req/s arriving (verdict). | — |
| **Expiry share** | Of the rows a listing scan reads, the fraction the `expires_at >= :now` filter removes (`Rows Removed by Filter` in the plan). | Rows removed by the status filter (drafts, withdrawn). |
| **Mail check** | `muzbar:ops:mail-check <address>`: queues one renewal mail and one alert mail to `<address>`, composed by the production adapters' code with fixed content. Persists nothing. | A real reminder (Scheduler) or a real alert (`ListingPublished`); `mailer:test`. |
| **Aligned** | The domain authenticated by DKIM (`header.d`) / SPF (`smtp.mailfrom`) is `muzbar.com` or a subdomain of it — the `From:` domain (DMARC relaxed alignment). | "passes" — SPF can pass for the relay's own domain and still not align. |
| **Inbox placement** | Where the receiving provider files the mail: **inbox** (any Gmail tab, Outlook Focused or Other) or **spam** (Gmail Spam, Outlook Junk, Yahoo Spam). | Delivery (accepted by the server) — a mail can be delivered into Spam. |
| **Fresh inbox** | A test mailbox at one provider with no contacts, no earlier muzbar mail, and no "not spam" / "move to inbox" action ever taken on a muzbar mail. | The owner's own long-lived mailbox. |
| **Round** | One mail check to each of the two fresh inboxes (Gmail, Yahoo): 4 mails. | — |

## User story

As **the owner**, I want **the final search page measured on the box with a realistic amount of
expired history, and the two mails sellers and members depend on shown to reach real Gmail and Yahoo inboxes with aligned authentication**, so that **I can close Phase 2 knowing the search
budget and the mail path hold — or with the numbers that say exactly which one does not**.

## In scope

- **Seeder:** `muzbar:search:seed-benchmark --expired=<n>` (default 0) — expired listings published in
  the past through the existing handlers (plan D2, D3).
- **The benchmark re-run on the box** (owner), all three passes, per the existing runbook plus
  `--expired`, with the evidence ADR-0026 d.3 asks for and the expiry share.
- **`muzbar:ops:mail-check <address>`** (plan D5), and the extraction that lets it share the
  production adapters' composition code.
- **The deliverability check** (owner): DNS records, two fresh inboxes (Gmail, Yahoo), Q6's rounds, per-mail
  evidence.
- **Runbooks** in `docs/infrastructure.md`: the benchmark section updated; a new *Mail deliverability
  (runbook)* with its log.
- Docs: ADR-0026 and ADR-0010 amendments, ADR-0031 note, roadmap, CLAUDE.md status, FORboehpyk.md.

## Non-goals (explicit — hold the line)

- **No tuning unless a gating scenario fails** (ADR-0026 d.4). No index (not even S-19's named
  partial index), no promoted column, no retention for expired rows, no PHP-FPM change. A failing
  scenario stops the gate and becomes its own slice (failure contract).
- **No change to `PostgresSearch` (beyond one `ponytail:` comment updated with the measured numbers), `/browse`, the k6 script or the bench Compose file.** The final
  query is measured as it ships.
- **Not benchmarked:** the public listing page (with its seller-profile join), `/alerts`,
  `SearchPort::hit()` in the worker, signed-in `/browse` (the 0-result slot's CSRF form is not on
  any scenario page — every scenario has results). None is a faceted search.
- **No 50-client run** — the 2026-11-25 FAIL is the record of what the box does at that load; the
  budget is the amended one.
- **No change to the two mails** — subject, templates, headers and links are tested as shipped. PRD
  #3's "single-click renewal links" is answered by ADR-0032's design (one link to "Your listings",
  renew stays a signed-in POST); this gate tests that mail, not the PRD's wording.
- **Not the other mail kinds** (verification, reset, password-changed, enquiry, answer). The mail
  check sends exactly the two the gate names.
- **The selection paths are not part of this gate** — Scheduler → claim → mail and
  `ListingPublished` → match → notice → mail are proven by `RemindRenewalsCommandTest`,
  `RenewalReminderMailTest`, `AlertMatchTest`, `AlertMailTest`; no filter sees them.
- **No relay switch, no bounce/complaint webhook, no DMARC report processing, no mail-tester
  integration.** A spam placement leads to a diagnosis, not to code in this slice.
- **No CI job** for either gate (ADR-0026 d.2: a shared runner measures the runner).

## Acceptance criteria (the Definition of Done checklist)

### A. Expired rows in the seed (code)

- [x] **AC-1 (expired, lawfully)** — `muzbar:search:seed-benchmark --listings=60 --expired=12
      --seed=7` into an empty `muzbar_test` (DAMA) exits 0 and leaves **72** `published` listings, of
      which exactly **12** have `expires_at < now` (expired) and **60** have `expires_at >= now`
      (live); drafts **6**, withdrawn **3** (unchanged). Every expired listing has
      `published_at ≤ seed start − 31 days`, `published_at ≥ seed start − 366 days`, and
      `expires_at = published_at + 30 days` (L-29, set by `publish()`, not by the seeder). Each has
      values and a `search_listing_text` row like a live one (they went through the same handlers
      and trigger).
- [x] **AC-2 (the live seed is unchanged)** — With the same `--seed`, the count maps the determinism
      test reads (per category, option label, currency), **restricted to live, draft and withdrawn
      listings**, are identical for `--expired=0` and `--expired=12` (savepoint technique of
      `testTheSameSeedGivesTheSameCountsPerCategoryOptionLabelAndCurrency`). Expired rows are drawn
      **after** every other row, so `--seed=1 --expired=0` reproduces the 2026-11-28 seed.
- [x] **AC-3 (invisible, and not in the scenarios)** — After `--listings=60 --expired=60`: `GET
      /browse` reports **60** results; every scenario URL the seeder printed answers 200 with ≥ 1
      `li.search-hit` and keeps its selections (the existing scenario test, run with this seed).
      Scenario URLs are built from live listings only.
- [x] **AC-4 (input contract)** — `--expired` accepts an integer 0…1 000 000; `--expired=lots`,
      `--expired=-1` and `--expired=1000001` exit **1**, name `--expired` on stderr, and write
      nothing (row counts all 0). Omitted = 0.
- [x] **AC-5 (the clock comes back)** — After the command returns — on success **and** after a refusal
      (the "not empty" refusal after a first seed) — the `Clock` port's `now()` is within 5 s of real
      time. *Amended at `/verify`:* that refusal returns before the clock moves, so it cannot prove
      the `finally`; a crash part-way through the expired loop is not tested (one process, a crash
      ends it — only a test process could leak the `MockClock`). Mutation (c) bites on the success path. The seeder still holds no SQL and names no table
      (`SeedSearchBenchmarkCommandTest::testTheSeederContainsNoSqlAndNamesNoTable`, unmodified).
      stderr reports `… N live, E expired, …`.

### B. The latency gate (owner, on the box)

- [x] **AC-6 (the run is the gate's)** — Run per `docs/infrastructure.md` §*Search: latency
      benchmark* on the box with the **deployed** image that contains section A (SHA recorded),
      `--listings=10000 --expired=<Q2> --seed=1`, then `ANALYZE`. Logged before the run: `nproc`,
      `free -m`, 1-min load **< 4** (else wait and repeat), and the **sha256 of the box's
      `bench/search.js` equal to `main`'s** (the 2026-11-27 invalid run).
- [x] **AC-7 (service pass)** — B1–B9 service p50/p95 recorded in the results log.
- [x] **AC-8 (explain pass — the evidence)** — `auto_explain` on `muzbar_bench` only, then `RESET
      ALL`. Recorded per gating scenario: the slowest statement and its top node; **every Seq Scan**
      on `listing_listing`, `listing_attribute_value` and `search_listing_text` with `Plan Rows`,
      `Actual Rows` and the reason (ADR-0026 d.3); the **expiry share** of the listing scans
      (`Rows Removed by Filter` against rows read); and B7's trigram statement time beside
      2026-11-25's **57.5 ms at 11 500 rows**. A seq scan on a *selective* leg is investigated even
      on a PASS.
- [x] **AC-9 (load pass — the verdict)** — `BENCH_MODE=load` exits **0**: for each of B1–B8,
      measured p95 **< 200 ms**, 0 failed requests, 100 % checks, **0 dropped arrivals**, and each
      `{bn:Bn,phase:measure}` threshold judged **≥ 290** samples (read from `load.json`, so nothing
      passes vacuously). B9 reported.
- [x] **AC-10 (clean up)** — `muzbar_bench` dropped (`pg_database` no longer lists it); bench
      containers, volume, network and box files removed; `MUZBAR_IMAGE` unset. A dated row set in the
      results log, marked **verdict**.

### C. The mail check (code)

- [x] **AC-11 (two mails, the production ones)** — `muzbar:ops:mail-check owner@example.com` exits 0
      and sends exactly **two** mails, both `To:` that address only, neither with `Reply-To`, `Cc` or
      `Bcc`:
      - **renewal** — subject `Your listing “<title>” expires on <date>` with `<date>` = the `Clock`'s
        now + 3 days, `j F Y`, UTC; templates `email/renewal_reminder.{txt,html}.twig`; its one link
        is the absolute `app_sell_drafts` URL;
      - **alert** — subject `New on muzbar: “<title>”`; templates `email/search_alert_match.{txt,html}.twig`;
        `List-Unsubscribe: <…/unsubscribe/alert/…>` equal to the body's "Stop these emails" link,
        and `List-Unsubscribe-Post: List-Unsubscribe=One-Click`.
      Both are composed by the **same method** the production adapter calls (plan D5), with the
      fixed content of plan D5. Output names the two kinds and says the worker sends them.
- [x] **AC-12 (input contract)** — An address Identity's `Email` refuses (`not-an-address`, one with
      an embedded newline, an empty string) exits **2** with one line on stderr and sends **no** mail. A
      missing argument is Symfony's usage error.
- [x] **AC-13 (writes nothing, reads no one)** — The command injects no repository, `Connection` or
      `EntityManager`; a run changes no row in any table (row-count snapshot before/after, test env).
      It logs nothing (the address must never reach a log line — ADR-0013).
- [x] **AC-14 (production mails unchanged)** — `RenewalReminderMailTest`, `RemindRenewalsCommandTest`,
      `AlertMailTest` and `AlertMatchTest` pass **unmodified** after the extraction.

### D. The deliverability gate (owner)

> **Waived by the owner, 2026-12-06 — not met.** After one counted round (Gmail: both mails in the
> inbox; a fresh Yahoo inbox: both in Spam, with SPF/DKIM/DMARC passing and aligned, links correct,
> mail-tester 9.5/10 — i.e. reputation, not configuration), the owner chose to judge deliverability on
> **real mail** rather than fresh test inboxes per round. AC-15 is met; AC-16–AC-18 stay unticked on
> purpose (the evidence is in the log); AC-19's log holds what was run. AC-22 replaces the verdict.
> **What this gives up:** real mail shows authentication and reputation, never placement — a Yahoo
> member whose verification mail lands in Spam looks like one who never verified. AC-22's
> per-provider verification rate is the proxy.

- [x] **AC-15 (the sending side, recorded)** — In the new runbook: the relay (Q3), `MAILER_FROM`,
      `DEFAULT_URI` as seen by **both** `app` and `messenger-worker` (`https://muzbar.com`), and the
      `dig +short` output for the Resend records of the sending subdomain `notifications.muzbar.com` (DKIM `resend._domainkey.notifications`, Return-Path CNAME `rsend.notifications`; amended at `/verify` and 2026-12-06), and
      `_dmarc.muzbar.com` (`v=DMARC1; p=<Q5>; rua=…`).
- [ ] **AC-16 (fresh inboxes)** — One fresh inbox each at **Gmail** and **Yahoo**, recorded by
      provider only (never the address, in git). *Amended 2026-12-06 (owner): Outlook.com is not
      tested.* **Known gap:** Microsoft (Outlook.com/Hotmail) is the provider most likely to Junk or
      `550 5.7.x`-reject a new sender on a shared relay IP, so a MET verdict says nothing about members
      on Microsoft mail. The runbook keeps Outlook.com as an optional third inbox for a later re-run.
- [ ] **AC-17 (per mail, from the receiving side)** — For each mail of each round, recorded from the
      provider's raw message: placement (**inbox**, with tab/folder, or **spam**); `Authentication-Results`
      `spf=pass` with `smtp.mailfrom` domain, `dkim=pass` with `header.d`, `dmarc=pass`; every link
      starts with `https://muzbar.com/`; after the round `jobs.messenger` reads `due: 0` and
      `failed` unchanged.
- [ ] **AC-18 (the verdict)** — **MET** when, in each of the Q6 rounds (≥ 24 h apart), all **4**
      mails (Gmail, Yahoo — AC-16) are placed in the **inbox**, with `dmarc=pass`, DKIM **aligned** (`header.d` =
      `muzbar.com` or a subdomain) and SPF **aligned** (Q4). No inbox was trained before its row was
      recorded.
- [x] **AC-19 (logged)** — A dated *Deliverability log* table under the runbook holds every row of
      AC-17, the verdict, and — for an alert mail at Gmail — whether Gmail showed its own
      "Unsubscribe" link (reported, never gating: Gmail decides that by reputation).
- [x] **AC-22 (real-mail monitoring — replaces AC-18, owner 2026-12-06)** — The runbook's
      §*Mail deliverability: real-mail monitoring* names the signals, where to read them and their
      thresholds; the owner reads them weekly for the first month after launch. Not a gate: it closes
      nothing and is not required for Phase 2's MET.

### E. Proof and docs

- [x] **AC-20 (tests bite)** — each mutation fails the named test (recorded in the commit message):
      - (a) expired listings appended to the scenarios' `$published` list → AC-3
      - (b) expired listings drawn before the live loop (interleaved) → AC-2
      - (c) the clock not restored (no `finally`) → AC-5
      - (d) backdated by 29 days instead of ≥ 31 → AC-1 (and AC-3's count). *The test won, on purpose:* proven
        for a fixed 29-day offset (every row live); a 29-day *base* under the random spread survives, because a
        12-row sample misses a 2-day window out of 335 days and a sample big enough to hit it (1 500 rows) costs
        14 minutes. The bound itself is asserted for every row drawn.
      - (e) the `--expired` range check removed → AC-4
      - (f) the mail check composing its own alert mail without `List-Unsubscribe` → AC-11
      - (g) the shared composition adding a `Reply-To` → AC-11 (and the production mail tests)
      - (h) the mail check skipping `Email` validation → AC-12
- [x] **AC-21 (docs)** — ADR-0026 dated amendment (results with expired rows; `--expired` under
      decision 6); ADR-0010 dated amendment (the relay, domain authentication, DMARC policy, the
      mail check as the operator's proof, the results); ADR-0031 dated note (expired rows measured;
      S-19's trigger read through ADR-0026 d.4); `docs/infrastructure.md` (benchmark runbook updated,
      deliverability runbook + log; §*Notification: search-alert mail*'s "proved at item 15's gate"
      pointed at the log); roadmap: item 15 ticked, both Phase 2 gates **MET** with dates (only after
      AC-9 and AC-18); CLAUDE.md status; FORboehpyk.md chapter.

## Failure contract

| Condition | Expected behaviour |
|---|---|
| `--expired` malformed or out of range | Exit 1 before any write, stderr names the option (AC-4). |
| The seed fails part-way (a refusal, a crash) | The global clock is restored in `finally` (AC-5); the database is the operator's to drop (`*_bench` is disposable). |
| The box's `search.js` differs from `main`'s, or load ≥ 4 before the run | The run is **invalid**: log it as such, fix, repeat. Never used as the verdict. |
| A gating scenario fails the load pass | **Gate not met.** Attribute per ADR-0026 d.4/d.5: CPU-bound → owner's call with the numbers; SQL-bound and the plan blames expired rows → the named upgrade (S-19's partial index, or text-table retention — a new decision, ADR) in **its own slice**, then re-run. Never a weaker threshold in this slice. |
| A seq scan on a selective leg on a PASS | Recorded with its reason and investigated; not "fixed" unless it fails a scenario (ADR-0026 d.3). |
| `mail-check` given a bad address | Exit 2, no mail (AC-12). |
| The relay refuses a mail (bad `MAILER_DSN`, unverified sender) | The worker retries, then the row lands in `failed` and Sentry gets a `critical`; `jobs.messenger.failed` grows. Fix the relay, `messenger:failed:retry` or `remove`, run the check again. The command cannot see it (async) — the runbook says to check `failed` after every round. |
| A link in a received mail is not `https://muzbar.com/…` | `DEFAULT_URI` is wrong in that container (CLAUDE.md footgun): fix the box `.env`, recreate `app` and `messenger-worker`, re-run the round. That round does not count. |
| A mail lands in Spam/Junk | **Gate not met** for that round. Do **not** mark it "not spam" before recording; record the raw `Authentication-Results` and any spam headers (`X-MS-Exchange-Organization-SCL`, Gmail's "why is this in spam" banner). Diagnose (auth first, then content), fix, and repeat with a **fresh** inbox at that provider if this one was trained. |
| `dmarc=fail` or DKIM not aligned | DNS/relay configuration, not code: fix the records (Q3/Q4), wait for TTL, re-run. |
| A provider rejects at SMTP (e.g. Outlook `550 5.7.x` on the relay's shared IP) | Recorded from the relay's activity log; the relay's problem (support ticket, dedicated IP, or a relay switch — an ADR-0010 decision). Gate not met until it clears. |
| A mail-check alert mail's "unsubscribe" is pressed | It names an alert that does not exist: the POST deletes nothing. Harmless; the runbook says so. |

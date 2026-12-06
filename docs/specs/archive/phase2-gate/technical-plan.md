# Technical Plan: phase2-gate

> The *how*. Disposable. Written after the feature-spec is drafted, approved with it before any code.
> Follows DDD canonical order — which, for a proof slice, is mostly a list of layers left alone.

Open questions Q1–Q7 are in the [feature spec](./feature-spec.md#open-questions-for-the-owner-the-spec-is-written-to-the-recommendation);
this plan is written to their recommendations.

## Decisions

| # | Decision | Recommendation | Alternatives considered |
|---|---|---|---|
| **D1** | **What "the final query" is, against what was measured** | Established by diffing `fedc5f8` (the image of the 2026-11-28 PASS) to `HEAD`. **`/browse`'s SQL differs by one predicate:** `matching()` now opens with `l.status = 'published' AND l.expires_at >= :now` (S-19, `listing-expiry`), and `:now` is one `Clock` read per `search()`. Same number of statements; `HIT_COLUMNS` is a refactor (same columns); `hit()` is the worker's (S-20), not a page. **PHP around it:** `BrowseParameters` extracted from `BrowseController` (`search-alert-subscribe`) — parsing only. **Templates:** `fedc5f8` is `listing-wizard`, **before `search-ui` (`db27aed`)** — so the PASS never rendered the final page (meaning-derived ids, `data-search-url`, the 0-result slot). Benign (no PHP, no SQL), but it is why this run is needed and not a formality. **Not on `/browse`:** the seller-profile join (`findPublished()`, public listing page), alerts. **What the expired rows change:** `listing_listing` and `search_listing_text` grow; nothing indexes `expires_at`, so the predicate filters rows the plans already fetch; the text table has no status or expiry column, so B6/B7's seq scans read every expired row before the join drops it (Risk 1). | Benchmark the deployed `HEAD`, unchanged. |
| **D2** | **Expired rows are published in the past, through the handlers, by moving Symfony's global clock** | `SystemClock` wraps the `clock` service, which FrameworkBundle registers as `new Symfony\Component\Clock\Clock()` with no inner clock, so it reads `Clock::get()` — the process-wide clock. For each expired listing the seeder does `Clock::set(new MockClock($publishedAt))`, then the **same** `DraftListingHandler` + `ReviseListingHandler(publish: true)` calls as a live one; `publish()` sets `published_at` and `expires_at = published_at + 30 d` itself (L-29). The previous global clock (`Clock::get()` taken once at the start) is put back in a `finally` (AC-5). The class stays SQL-free (search-benchmark AC-2's scan) and lawful by construction (ADR-0026 d.6): every expired row is one a seller could have produced a month ago. A comment at the call site says why the global and not an injected clock. | **`UPDATE listing_listing SET expires_at = …`:** breaks the no-SQL scan, bypasses L-29 (`expires_at` set only by publish/renew) and leaves `published_at` contradicting it. **Constructing second handler instances with a past `Clock`:** four more constructor dependencies (repository, `Categories`, dispatcher × 2 handlers) to say the same thing; fine as a fallback if `Clock::set()` ever stops reaching `SystemClock`. **Shifting `app-bench`'s clock forward 31 days:** expires every row, live ones too. **Waiting 30 days:** no. |
| **D3** | **Shape of the expired set** | `--expired=E` (0…1 000 000, default 0; validated like `--listings`). Drawn **after** the live/draft/withdrawn loop, so a given `--seed` with `E = 0` reproduces the earlier seed exactly and the live part never depends on `E` (AC-2). Each expired listing: leaf (same Zipf), values (same `values()`), title (same generator — so B6/B7's words match expired titles too and the expiry filter does real work), price, seller from the same pool; `published_at` = seed start − 31 d − `mt_rand(0, 334 · 86 400)` s (whole seconds). **Not** added to `$published` — the scenarios are built from live listings only, so every URL still has hits (AC-3). Progress and the summary line report live and expired apart. | **Expired rows interleaved** with live ones: changes every live row for the same seed (mutation (b)). **`published_at` all on one day:** unrealistic for the sort and the planner's statistics. **Expired drafts/withdrawn:** not a thing — expiry is about published listings. |
| **D4** | **The latency run: the existing runbook, `--expired`, and the explain pass this time** | Same commands as 2026-11-28 (ADR-0026 d.1 as amended, d.2), seeded `--listings=10000 --expired=10000 --seed=1` (Q2). Unlike 2026-11-28, the **explain pass is mandatory** — the gate asks for plans as evidence (d.3). New readings for the log: the expiry share of the `listing_listing` scans, the `search_listing_text` seq-scan row counts, and B7's trigram time against 57.5 ms at 11 500 rows. **Tuning only on a failing gating scenario** (d.4). **S-19's `ponytail:`** ("add a partial index … when EXPLAIN on real volume shows expired rows dominating the scan") is read through d.4: the gate records how large the expiry share is; an index needs a failing scenario. Its comment gets the measured numbers (T16), nothing else. | **Skip the explain pass, as on 2026-11-28:** the gate wording asks for chosen plans. **Also run 30 000 expired:** one run is the gate; the explain pass gives the slope. |
| **D5** | **`muzbar:ops:mail-check <address>` sends the production mails through the production path** | **Extract, don't copy.** `RenewalRemindersForListing` gains `public function compose(string $to, string $title, \DateTimeImmutable $expiresAt): TemplatedEmail`; `send()` becomes "find the seller's address, `compose()`, `send()`". `SubscribersForNotification` gains `public function compose(string $to, SearchAlertId $alert, array $searchQuery, MatchedListing $listing): TemplatedEmail` (the headers included); `tell()` becomes "find the address, `compose()`, `send()`". The command `Infrastructure/Shared/Observability/MailCheckCommand.php` (beside `SentryCheckCommand`) injects the two adapters, `Clock` and `MailerInterface`; parses the argument with Identity's `Email::fromString()` (exit 2 on `InvalidEmail`/any refusal); composes **renewal** (title `Fender Player Stratocaster, 3-Tone Sunburst`, expires = `Clock` now + 3 days) and **alert** (same title, price `649.00` `EUR`, a fresh `SearchAlertId` and Notification `ListingId` from `Uuid::v7()`, search query `['q' => 'stratocaster']`); sends both through `MailerInterface` — which, in prod, is the `async` bus → `messenger-worker` → `MAILER_DSN`, exactly the path the real mails take. Prints `Queued 2 mails (renewal, alert) — messenger-worker sends them; check jobs.messenger.` Logs nothing. The listing link and the unsubscribe link name ids that do not exist on prod (a 404 / a POST that deletes nothing) — inert, and stated in the runbook. | **Call `send()`/`tell()` with in-memory aggregates:** needs a real account id per inbox and a `Listing` built around L-2/L-13 with fake facts (`ListingFactory`'s bypass, in production code). **Copy the `TemplatedEmail` building into the command:** two copies drift, and the check would then prove the copy. **Q1 (b), (c):** see the spec. |
| **D6** | **Deliverability procedure (owner): authenticate the domain, three fresh inboxes (two since 2026-12-06 — Outlook.com dropped, spec AC-16), two rounds, read the receiving side** | Runbook §*Mail deliverability (runbook)*: (0) record Q3's facts and `DEFAULT_URI` in **both** containers (`docker compose exec <svc> php bin/console debug:container --env-var=DEFAULT_URI`, or `printenv`); (1) DNS at the registrar: SPF `include:` the relay, the relay's DKIM record for `muzbar.com`, a custom Return-Path CNAME if the relay offers one (Q4), `_dmarc` `v=DMARC1; p=none; rua=mailto:<owner>` (Q5); verify with `dig +short`; (2) three fresh inboxes; (3) per round: `docker compose exec app php bin/console muzbar:ops:mail-check <inbox>` × 3, then `jobs.messenger` → `due: 0`, `failed` unchanged; (4) per mail: placement and the raw headers — Gmail *Show original*, Outlook.com *View message source*, Yahoo *View raw message* — copy `Authentication-Results` (and Outlook's `X-MS-Exchange-Organization-SCL` if present); (5) **never** move or mark a mail before its row is written; (6) round 2 ≥ 24 h later. Log by provider, never by address. | **mail-tester.com as the gate:** a score, not a placement at the three providers named; fine as a diagnostic after a spam placement. **The owner's personal mailbox:** trained and whitelisted — proves nothing. |
| **D7** | **ADR work: three dated amendments, no new ADR** | **ADR-0026** amendment: the gate run (results, expiry share, the `fedc5f8`-predates-`search-ui` note), and decision 6 extended — expired rows are published in the past through the handlers (`--expired`). **ADR-0010** amendment: the relay and domain authentication (the records, DMARC `p=none`, alignment), the mail check as the operator's proof (ADR-0013 d.7's shape), the results — and the follow-up to raise DMARC after a clean month. **ADR-0031** dated note: expired rows measured at the gate; S-19's trigger is a failing scenario (D4). **Q3 answered: Resend → new ADR-0035** (*Transactional mail through Resend over SMTP*): alternatives Postmark/SendGrid (§3's names) and Resend's HTTP transport (`symfony/resend-mailer`, a package for what a DSN already does); consequences: the `send.` subdomain records, the API key as `MAILER_DSN`'s password in the box `.env` only, `.env.example`'s placeholder updated. Constitution §3's row becomes "Postmark/SendGrid/Resend" → "Resend (ADR-0035)". Constitution unchanged (§7's budget and §8's relay rule are what is being proven). | **A "deliverability" ADR regardless:** nothing is decided that ADR-0010 does not already own unless the relay changes. |
| **D8** | **Two PRs** (Q7) | PR 1 `phase2-gate: tooling` (T1–T11): `/verify`, merge, deploy. Owner runs the gates (T12–T15) on the deployed SHA. PR 2 `phase2-gate: gates met` (T16–T17): results, amendments, ticks. If a gate fails, PR 2 records the failure and the roadmap gets the fix slice instead of a tick. | **One PR with a branch image on the box:** ADR-0026 d.2 says deployed SHA, and the 2026-11-25 branch image was deployed to production by mistake. |

## Domain layer (pure PHP)

**No change.** No aggregate, invariant, value object, domain event or port is added or modified.
Exercised as they are: `Listing::publish()` (L-29 sets `expires_at` from the `Clock` instant it is
handed — which is what makes D2 lawful), `Listing::isLiveAt()` / the S-19 fragment (L-30).

## Application layer

**No change.** Driven by the seeder as before: `DraftListingHandler`, `ReviseListingHandler`
(`$publish = true`), `WithdrawListingHandler`, `CreateCategoryHandler`, `DefineAttributeHandler`.

## Infrastructure layer

- **Persistence:** none. No mapping, adapter, migration or `schema_filter` change.
- **Benchmark seeder** — `Infrastructure/Shared/Benchmark/SeedSearchBenchmarkCommand.php`: `--expired`
  option (D3), one `seedExpired()` method after `seedListings()` (D2), summary line. Nothing else.
- **Mail composition** — `Infrastructure/Identity/Integration/RenewalRemindersForListing.php` and
  `SubscribersForNotification.php`: `compose()` extracted (D5); `send()`/`tell()` behaviour unchanged
  (AC-14). Docblocks: "`compose()` is also the mail check's — never build these mails elsewhere."
- **Ops command** — `Infrastructure/Shared/Observability/MailCheckCommand.php` (D5). Autoconfigured
  (`#[AsCommand]`), no `services.yaml` entry.
- **HTTP / UI / Async / Schedule:** none. **DI:** none beyond autowiring.

## Interface boundary & input contract

| Surface | Accepts | Answers |
|---|---|---|
| `muzbar:search:seed-benchmark --expired=<n>` | integer 0…1 000 000; omitted = 0 | as before; `n` expired listings extra; exit 1 + named option on anything else, before any write |
| `muzbar:ops:mail-check <address>` | one address `Email::fromString()` accepts | exit 0, two mails queued to it; exit 2 + one stderr line, no mail, otherwise |
| `RenewalRemindersForListing::compose()` | `to`, title, expiry instant | the renewal `TemplatedEmail` (no `from` — `mailer.yaml`) |
| `SubscribersForNotification::compose()` | `to`, alert id, the alert's browse query, a `MatchedListing` | the alert `TemplatedEmail`, `List-Unsubscribe` + `-Post` set |
| `/browse` | unchanged | unchanged — measured |

## Data & migrations

**None.** The bench database is scratch and dropped (AC-10). Two facts for the runbook, found while
planning:

- **Seeding now fills `muzbar_bench.messenger_messages`.** In `prod`, `ListingPublished`'s listener
  enqueues one `MatchSearchAlerts` per publish on `async` (ADR-0034 d.1) — ~20 000 rows at Q2's seed,
  never consumed (no worker on the bench database), dropped with it. The runbook's "it still sends
  nothing" stays true but gains this sentence and **"never run `messenger:consume` in `app-bench`"**
  (it carries the production `MAILER_DSN` through `env_file: .env`).
- The seed takes ~2× the 2026-11-28 time (214 s for 11 500 rows) — budget ~8 min.

## Test plan

- **Domain unit:** none (no Domain change).
- **Functional (DAMA), `SeedSearchBenchmarkTest`:** AC-1 (shape with `--expired`), AC-2 (live count
  maps equal across `E = 0` / `E = 12`, savepoint), AC-3 (scenario test with `--listings=60
  --expired=60`, plus `/browse` reports 60), AC-4 (three bad values), AC-5 (clock within 5 s after a
  success and after the "not empty" refusal). Each seed costs ~1 min (Brand options); group them as
  the existing tests do. Search-benchmark's existing tests stay green unmodified.
- **Functional, `MailCheckCommandTest`** (`KernelTestCase` + `MailerAssertionsTrait`; mail is `sync`
  under `APP_ENV=test`): AC-11 (two mails, recipients, subjects, templates, headers, no
  `Reply-To`/`Cc`/`Bcc`, `List-Unsubscribe` = body link), AC-12 (three bad inputs → exit 2, 0 mails),
  AC-13 (row counts unchanged; the constructor's parameter types — a reflection assertion — hold no
  repository, `Connection` or `EntityManagerInterface`).
- **Regression:** AC-14's four test classes unmodified.
- **Bite proof (AC-20):** (a)–(h) one at a time, the named test red, revert; recorded in the commit.
  (a) needs `--expired` ≥ `--listings` so the inflated B8 page count overshoots — confirm it bites at
  `/implement`, and if it does not, add a direct assertion that no scenario URL's B8 page exceeds the
  live pages (the test won, on purpose — say so in the AC).
- **CI parity:** once with `php -d zend.assertions=-1`; `make test` twice in a row.
- **Manual (owner):** AC-6…AC-10 (box), AC-15…AC-19 (DNS, inboxes).

## Risks / open questions

1. **The text table grows with history and nothing bounds it.** B7's trigram scan was 52–57.5 ms at
   11 500 rows (2026-11-25) and reads every `search_listing_text` row; at Q2's seed it reads ~21 500.
   Linear growth puts the statement near ~110 ms and B7's service p95 (102 ms then) somewhere around
   150–170 ms — inside 200 ms, but the closest scenario. If it fails, the remedy is **not** S-19's
   partial index on `listing_listing` (the scan is on the text table): it is a live-only text table or
   retention, both ADR-0025/0031 decisions → its own slice (failure contract).
2. **The global clock is process-wide.** Anything else in the seeding process reading the `clock`
   service sees the past while an expired listing is written (Messenger's Doctrine transport stamps
   `available_at` itself, so the queued `MatchSearchAlerts` are unaffected either way; the bench DB is
   dropped). The `finally` is load-bearing; AC-5 tests both exits.
3. **`compose()` is public on two adapters** — PHP has no package visibility. A reviewer must catch a
   third caller that is not the mail check (docblock says so). Acceptable: the alternative is a copy.
4. **Q3: Resend, domain unverified, A records only** — DNS propagation and Resend's verification are
   owner wall-clock time, and until they finish prod's transactional mail is likely refused at the relay. Start T12 on day 0 — it has no dependency on PR 1.
5. **Deliverability is a property of reputation as well as configuration.** A new sending domain with
   ~12 mails may still land in Spam at one provider with perfect authentication. The failure contract
   says what to record; repeated failure is a relay/domain-warming decision for the owner, not code.
6. **`MAILER_FROM` is the envelope sender** (`mailer.yaml`), so bounces go to `no-reply@muzbar.com`
   unless the relay rewrites the Return-Path. Whether that mailbox exists is recorded in the runbook
   (AC-15), not fixed here.
7. **Surfaced, not fixed:** search-ui's AC-0 ("10 req/s re-run passed") was met on an image that
   predates search-ui. This run closes that gap; the ADR-0026 amendment says so.

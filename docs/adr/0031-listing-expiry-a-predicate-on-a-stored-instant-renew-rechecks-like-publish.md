# ADR-0031: Listing expiry is a predicate on a stored instant; "now" is the `Clock`'s, bound into SQL; renew re-checks like publish

- **Status:** Accepted
- **Date:** 2026-12-02
- **Established by** the `listing-expiry` slice ([spec](../specs/archive/listing-expiry/feature-spec.md)
  Q1–Q9; [plan](../specs/archive/listing-expiry/technical-plan.md) D1–D13; owner accepted every
  recommendation, 2026-12-02) — Phase 2 item 11.
- **Amends** ADR-0021, ADR-0023 and ADR-0030 — see the dated 2026-12-02 amendments at the foot of
  each. **Cross-references** ADR-0012 (no recurring work is introduced; its d.5, cron vs Scheduler,
  stays open for item 12).

## Context

PRD §6: *"Active advertisements automatically expire and hide from public view after 30 days …
renewal … extend visibility by another 30-day block."* Constitution §4 gives Listing the 30-day
lifecycle. ADR-0021's Consequences guessed that expiry would *"add a status and a transition"*.
Forces:

- **A job can be late, skipped or crashed.** ADR-0012 needed three signals to make one silent job
  observable. A listing left public past its 30 days is exactly that failure, and nobody would see it.
- **Tests need to move time.** The database's clock cannot be moved; the `Clock` port can.
- **Every listing anyone can see should have passed the schema recently** — ADR-0021 d.2/d.3 say a
  write that makes a listing public checks it.
- **Item 12 (reminder) and item 14 (alerts)** come later and must not be precluded.

## Decision

1. **"Expired" is a predicate, not a status (D1).** `listing_listing.expires_at timestamptz(0) NULL`
   is stored; *expired* is `now > expires_at`, decided by every reader when it reads. There is no
   `ListingStatus::Expired`, no job, no sweep. An expired listing is still `Published` for every
   write rule (D5): its seller edits it (L-13, L-15 bite), withdraws it, renews it.
2. **L-29 (D2):** `expiresAt` is set by `publish()` to `publishedAt + LIFETIME_DAYS` and by
   `renew()` to `now + LIFETIME_DAYS`, by nothing else; null exactly when `publishedAt` is null.
   `Listing::LIFETIME_DAYS = 30` is a domain constant (Q8). No CHECK, no index (D9).
3. **L-30 (D3): live = `Published ∧ now ≤ expiresAt`** — live *at* the expiry second (I-18's
   convention). Three copies exist: `Listing::isLiveAt()`, `DbalSellerDrafts::findPublished()` and
   `PostgresSearch::matching()` (S-19), each pinned on both sides of the boundary. A NULL
   `expires_at` is not live (fails closed). **Every new public reader adds the predicate.**
4. **"Now" is the `Clock`'s, bound as `:now`, never `now()` (D4)** — read **once** per request
   (`PostgresSearch::search()` passes one instant to every statement). Scans in
   `SearchIsolationTest`/`ListingIsolationTest` refuse database clock functions. The migration's
   backfill is the one exception: deploy time is what it means.
5. **L-31 (D7): renew follows publish's gate.** L-6 → `Published` (live or expired) → L-2 → in-force
   stored values (L-14 shape) → L-13 → assign `expiresAt = now + 30 d`. `publish()` and `renew()`
   share one private `assertPublishable()`. Always from now (no stacking, no cap, Q2); never moves
   `publishedAt` (no bump, Q5); renewable forever (Q4). Runs inside `holdSteady()` (ADR-0019 d.5).
6. **L-21 narrows to "live" (D6).** Earlier enquiries can still be answered and reported.
7. **No domain event (D8).** Item 14 adds `ListingRenewed` if it needs one.
8. **Backfill = migration time + 30 d (D10)**, for published and withdrawn rows, idempotent
   (`WHERE expires_at IS NULL`), so a deploy hides nothing.
9. **"Your listings" computes `expired` in its own SQL with the same `:now` (D13)** — never in PHP or
   Twig.

## Alternatives

- **B. `ListingStatus::Expired` written by a scheduled job.** A late or dead job leaves gear public,
  silently; a fourth transition; a seller's edit racing the job is a lost update on `status`; and a
  Listing state written by someone other than its seller. Rejected.
- **C. Both a predicate and a status job.** Two definitions that can disagree. Rejected.
- **`now()` in SQL.** Untestable without waiting 30 days; disagrees with the whole-second `Clock` at
  the boundary; frozen at transaction start. Rejected.
- **Renew from the current expiry (stacking).** Needs a cap — a rule to maintain. Rejected (Q2).
- **Backfill `published_at + 30 d`.** Hides every listing older than 30 days on deploy. Rejected.

## Consequences

- **Easy:** hidden at the second; no recurring work; item 12's reminder is a query on `expires_at`
  and can key idempotency on its value; every visible listing passed the schema ≤ 30 days ago.
- **Hard:** three copies of "live" — a fourth reader (sitemap, feed, API, item 14) must add it.
- **Expired rows stay `published` forever** — the table grows with history. `ponytail:` comment at
  S-19 names the upgrade (a partial index or retention) when `EXPLAIN` on real volume demands it;
  item 15's benchmark should seed expired rows.
- **Fixtures must be relative to the real now** — a suite publishing at fixed dates goes dark 30
  days later with no code change.
- **A bench DB seeded > 30 days ago is empty to the reads** — reseed (ADR-0026's runbook).

## Amendment, 2026-12-02 — L-32/L-33; the reminder selection is the fourth copy of "live"

Recorded by the `listing-renewal-reminder` slice ([ADR-0032](./0032-renewal-reminders-on-scheduler-a-claim-then-mail-in-one-transaction.md)).

1. **L-32 (due for a renewal reminder):** live (L-30), `expiresAt ≤ now + RENEWAL_REMINDER_DAYS`
   (3, inclusive), and `renewalRemindedFor ≠ expiresAt`. **L-33 (once per period):**
   `remindToRenew()` sets `renewalRemindedFor = expiresAt` and nothing else writes it;
   `publish()`, `renew()`, `withdraw()` and `revise()` never touch it. A period is one value of
   `expiresAt`, so L-29's "always from now" is what starts the next one.
2. **Decision 3's list grows to four copies of "live":** `Listing::isLiveAt()`,
   `DbalSellerDrafts::findPublished()`, `PostgresSearch::matching()` and
   `DoctrineListingRepository::dueForRenewalReminder()` (with `countDueForRenewalReminder()`, same
   predicate). Each binds `:now` from the `Clock` (decision 4); `ListingIsolationTest`'s
   clock-function scan now covers `DoctrineListingRepository.php`.
3. **The "Easy" consequence held:** idempotency is keyed on the value of `expires_at`, no index was
   needed, and still no job decides visibility — the reminder job only mails.

## Amendment, 2026-12-04 — a reader that reuses the fragment adds no copy

Recorded by the `search-alert-match` slice ([ADR-0034](./0034-search-alert-matching-enqueue-only-listener-one-fragment-one-notice-derived-unsubscribe.md)).

1. **Alert matching is a new public reader that adds no copy of "live"**: `SearchPort::hit()` reuses
   `PostgresSearch::matching()`, which has it. The count stays at **four**; a scan of
   `PostgresSearch.php` pins `expires_at >= :now` to exactly one occurrence.
2. **The rule "every new public reader adds the predicate" now reads "adds it or reuses a fragment
   that has it"** — reuse is preferred.

## Note, 2026-12-06 — expired rows measured (phase2-gate)

The benchmark seeded 10 000 expired listings beside 10 000 live ones and passed (ADR-0026, 2026-12-06
amendment): expired rows are 87 % of what S-19's predicate removes, and p95 rose 10–55 ms over the live-only run (which also predates S-19 itself). S-19's
`ponytail:` now reads its trigger through ADR-0026 d.4 (a gating scenario failing a re-run) and names
the catch the measurement found: the closest scenario (B7) pays in `search_listing_text`, which keeps
expired rows, so a partial index on `listing_listing` would not move it.

## Amendment, 2026-12-25 — a second public read shares the predicate ([ADR-0045](./0045-gear-reference-a-curated-brand-and-model-list-in-editorial-matched-by-name-on-read.md))

`DbalSellerDrafts::liveWithBrand()`, the listings on an article page, uses the same private `LIVE` constant as
`findPublished()`. The number of copies of "live" does not grow.

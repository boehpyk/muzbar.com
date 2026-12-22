# Feature Spec: identity-erasure

> The *what & why*. Disposable. Realises the erasure specification ADR-0009 and ADR-0012 left
> "specified and unbuilt", and the "on the erasure list" entries of ADR-0009's amendments, ADR-0010,
> ADR-0029, ADR-0030, ADR-0033, ADR-0034, ADR-0036. New ADR-0044.

- **Feature:** identity-erasure — delete an account and everything that belongs to the person
- **Bounded context(s):** `Identity` (orchestrates; owns the account, challenges, queued mail to the
  address, the pre-launch signup); `Listing`, `Directory`, `Notification` (each deletes its own rows
  behind Identity's port). `Catalog`, `Editorial`, `Search` hold no personal data (Search's text table
  cascades from `listing_listing`).
- **Related PRD items:** Constitution §8 (GDPR); owner scope addition 2026-12-21 ("deleting a user
  means deleting all entities which belong to him")
- **Status:** Approved 2026-12-22 (Q1–Q5 at the planner's recommendation)
- **Date:** 2026-12-21
- **Slice order:** 3 of 3, after [admin-users](../admin-users/feature-spec.md) (the Delete button lives
  on its account page).

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Erase** | Delete an account and every row anywhere that is about the person, immediately and completely. | *Prune* — retention-driven, hourly, `expires_at`-only (ADR-0012); erasure ignores retention windows. *Take down* — hides, deletes nothing. |
| **Personal data holder** | A context that keeps rows keyed by the person's id (seller, owner, buyer, subscriber) — each erases its own. | — |
| **Residual** | Personal data erasure deliberately does not reach (backups, Sentry, logs, mail already delivered). Listed, not hidden. | — |

## User story

As the **admin**, answering a deletion request (or removing an abusive account), I want one action that
removes the account and everything the person owns or wrote on muzbar, so that nothing about them
remains in the live database and I never have to hunt tables by hand.

## In scope

- `POST /admin/users/{id}/erase` from the account page, confirmed by **typing the account's email**.
- Deleted: the account, both challenge tables, queued/failed mail **naming** their address (recipient or
  `Reply-To`, so undelivered answers of an erased seller too) or carrying one of their enquiries, the pre-launch
  signup row; their listings (all statuses) with attribute values and search text; their seller
  profile; every enquiry where they are **buyer or seller**; their places (rooms inside); their search
  alerts and alert notices.
- `ErasureCompletenessTest` — a scan of **every** table that fails when a table holds the person after erasure.

## Non-goals

- No self-service "delete my account" on `/account` (Q1 — the same handler later).
- No erasure of an **admin** account from the web (I-31) — revoke `ROLE_ADMIN` on the console first.
- No soft delete, grace period, undo, export, or "erased users" audit table (keeping a record of whom we
  erased is keeping data about them; Q3).
- No reach into backups, Sentry, container logs or mail already delivered — documented residuals.
- No mail to the person ("your account was deleted") — Q2.

## Acceptance criteria

- [x] AC-1: Route under `/admin/users`, both locks; POST only; CSRF before lookup (same 403 for every id).
- [x] AC-2: The confirmation field must equal the account's email after `Email` normalisation; otherwise
  422 "Type the account's email to confirm.", **nothing deleted**.
- [x] AC-3: Erasing an account holding `ROLE_ADMIN` → 422 "An admin account cannot be deleted here.
  Revoke the role on the console first.", nothing deleted (I-31 — covers "not yourself" and "never the
  last admin").
- [x] AC-4: After a successful erase, **`ErasureCompletenessTest`**: a fixture person with at least one row
  in every table listed in the technical plan's D3 (as seller *and* buyer, owner, subscriber, with a
  queued and a `failed` mail, a signup row, both challenges) is erased; then every table in the
  `public` schema is scanned — every `uuid` column for the id, every text/`jsonb`/`bytea`-as-text column
  for the email — and **no row matches**. The scan discovers tables from `information_schema`, so a
  future table is seen. **Amended at T0:** a scan is vacuous for a table the fixture has no row in, so
  every table must also be classified: the person was found in it before the erase, or it is on a named,
  commented list of tables that hold no person. Listing values and search text are asserted by listing id.
- [x] AC-5: **Other people are untouched:** a second person's listing, place, alert, enquiry (incl. one
  with the erased person as the other party — that row goes, it is about both), queued mail, and a mail
  whose address *contains* the erased address as a substring (`xann@example.com` vs `ann@example.com`) all survive.
- [x] AC-5a (added at T0): queued **and** `failed` relay mail goes in all three directions: an answer whose
  `Reply-To` is the erased seller; an enquiry the erased buyer wrote, addressed to somebody else; anything
  addressed to them. An address with an apostrophe (`o'brien@example.com`) is found.
- [x] AC-6: The erased person's public listing and place pages are the one 404; `/browse`, `/places`
  and search text no longer find them; the search alert they held never fires.
- [x] AC-7: A browser still signed in as the erased person is anonymous on its next request (the user
  provider no longer finds them) — no 500.
- [x] AC-8: **Order and retry:** a failure injected after any holder (test double throwing) leaves the
  account row **present**; re-running the erase completes it and AC-4 holds. The account row is the
  last delete; the challenge rows go before it (ADR-0012 spec, rule 1).
- [x] AC-9: Listing's deletes run inside `Categories::holdSteady()` (recording double) and delete
  attribute values **before** the listings they are found through.
- [x] AC-10: Isolation: `IdentityIsolation` (new, copied from `CatalogIsolationTest`) — Identity's
  Domain/Application import nothing from other contexts and Identity's Infrastructure names no other
  context's table; each holder adapter names only its own context's tables.
- [x] AC-11: 303 to `/admin/users` with flash "Account deleted."; nothing about the person logged at any
  level (the id at most — Q4).
- [x] AC-12: Mutations — (a) the account row deleted first; (b) challenges after the account;
  (c) values deleted after listings; (d) enquiries by `seller_id` only (buyer rows left); (e) queued
  mail matched by bare substring (AC-5's `xann@` mail deleted); (f) a holder not registered (tag
  removed) — AC-4 must catch it; (g) I-31 removed; (h) confirmation not checked; (i) Listing deletes
  outside `holdSteady()`; (j) `failed` queue skipped; (k) the
  address token not slash-escaped (`o'brien@`); (l) relay mail not discarded by enquiry id.

## Failure contract

| Condition | Expected behaviour |
|---|---|
| Bad CSRF | 403 before lookup |
| Unknown/malformed id | 404 (an erased account's page is a 404 too) |
| Wrong confirmation / admin account | 422, nothing deleted |
| A holder throws mid-way (DB error) | 500 logged at error (Sentry, ids only); account row and later holders untouched; re-run completes |
| The person writes concurrently (an in-flight request recreates a row) | possible leftover, which a re-run cannot remove once the account is gone (404): delete it by hand with the runbook's orphan query (documented ceiling; corrected at `/verify`) |

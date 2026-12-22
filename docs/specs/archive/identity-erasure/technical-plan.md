# Technical Plan: identity-erasure

> New ADR: **ADR-0044 — erasure: Identity orchestrates through its own port, each context deletes what
> it holds, the account row last.** Amends ADR-0009 (the list is now code + a scan), ADR-0012 (the
> erasure specification realised), ADR-0010 (the queue is reached by address), ADR-0019 (Identity's port
> implemented by three contexts' adapters — `RelayForListing`'s direction, reversed).

## Decisions

**D1 — Orchestration through Identity's own port, not an event.** Identity's Domain declares
`Port/PersonalDataHolder` — `eraseAllOf(UserId $person): void`, *"delete every row you keep about this
person; idempotent"*. Each holding context implements it **in its own Infrastructure**
(`Infrastructure/Listing/Integration/ListingPersonalData`, `…/Directory/Integration/DirectoryPersonalData`,
`…/Notification/Integration/NotificationPersonalData`), so table names stay with their owners
(ADR-0019 d.4) and Identity imports nothing. `EraseUserHandler` receives `iterable<PersonalDataHolder>`
(tagged `app.personal_data_holder`, `_instanceof` autoconfig).
Rejected: **`UserErased` after deleting the account** — the account must go *last* (below), and a
listener failing after it is gone leaves data nobody can find again. Rejected: **`UserErasureRequested`
before** — listeners that must all succeed, in order, before the next step are a call list pretending
to be decoupled; a port says what it is. Rejected: an Identity handler calling three contexts'
Application commands — Identity's Application would import them.

**D2 — The adapters delete with SQL; no per-context Application command.** ADR-0012: an aggregate
governs its transitions, not its non-existence; a set-based `DELETE` bypasses no rule. The part that
can be wrong is the **selection and its order**, and it lives in each adapter, tested by AC-4/AC-5.
(A per-context `Erase…` command would be three handlers with nothing to decide.)

**D3 — What is deleted, in order.** Rule: *delete what is found through a row before that row* — so a
crash never leaves rows that can no longer be found.
1. Holders, any order, each in **its own transaction**:
   - **Notification:** `notification_alert_notice WHERE subscriber_id`, `notification_search_alert WHERE subscriber_id`.
   - **Listing** (inside `Categories::holdSteady()`, ADR-0019 d.5 — uniform, though deletes only make
     Catalog's guards more permissive): `listing_enquiry WHERE buyer_id = :p OR seller_id = :p`
     (ADR-0009 2026-12-01: either party); `listing_attribute_value WHERE listing_id IN (SELECT id FROM
     listing_listing WHERE seller_id = :p)`; `listing_seller_profile WHERE seller_id`;
     `listing_listing WHERE seller_id` (→ `search_listing_text` by its `ON DELETE CASCADE`).
   - **Directory:** `directory_service_provider WHERE owner_id` (rooms are inside the row).
2. **Identity, last, in this order:** queued mail to the address (`messenger_messages`, every
   `queue_name` incl. `failed`, `body LIKE` the **serialised address token** `s:<len>:"<email>"` with
   wildcards escaped — exact, so `xann@` ≠ `ann@`; `MessengerBodyShapeTest` pins the token against a
   real serialised `SendEmailMessage`, so a serializer change fails loudly); `prelaunch_signup WHERE
   email`; both challenge tables `WHERE user_id` (ADR-0012 spec rule 1); **`identity_user` last** —
   everything above is found through the account (the address is read from it), so a crash at any step
   leaves the account with less data and a re-run finishes (AC-8). The Identity deletes are behind a
   second Identity port method on `UserRepository`/a `QueuedMail` port (`discardTo(Email)`) — the
   queue table is framework infrastructure, the address is Identity's.

**D4 — No shared transaction.** Each holder commits on its own; the retry is the recovery. One
transaction across contexts would need an Identity-owned port that brackets other contexts' writes —
a coupling invisible at every call site — and it would stop being possible the day one context leaves
PostgreSQL. The window between holders is benign by D3's order (ADR-0009 d.5's rule, a fourth answer:
*many contexts, the identity row is the commit point, deleted last*).

**D5 — I-31: an admin account is not erasable from the web.** `User::assertErasable()` throws
`AdminAccountNotErasable` — a deletion **with a rule** lives on the aggregate (Editorial E-11's
`assertDeletable()` precedent). One rule covers "not yourself" (the actor is an admin) and "never the
last admin". The confirmation (typed email) is UI, checked in the controller before the command.

**D6 — Completeness is a scan, not a list** (AC-4). "On the erasure list" was a promise in eight ADRs;
`ErasureCompletenessTest` makes it a failing test: every `uuid` column and every text-like column of
every table, discovered at run time. A new table keyed by a user id is red until its context's holder
deletes it — or the exemption list says why not.

**D7 — Residuals, documented in ADR-0044 and docs/infrastructure.md:** `pg_dump` backups until
rotation; Sentry (scrubbed, retention per plan); container logs; mail already delivered; **text the
person wrote that is queued to someone else** (a relay enquiry to a seller sits in `messenger_messages`
until delivered and in `failed` forever — found by the recipient's address, not theirs; Q5); other
members' `notification_alert_notice` rows naming a deleted listing id (no personal data). Redis:
sessions die at the next refresh (AC-7); limiter keys keyed by the id expire on their own.

**D8 — No event, no mail, no record.** Nothing listens; a "you were erased" mail is Q2; a log line names
the user id at most (Q4).

**D9 — Settled at T0 (2026-12-22), superseding the text above where they differ.**
- `QueuedMail` has two methods: `discardNaming(Email)` and `discardMentioning(string ...$ids)`. The body is
  `addslashes(serialize(…))`, so the token is `addslashes('s:<len>:"<email>"')`, matched with `strpos()`
  (no `LIKE`, no wildcards). A non-UTF-8 body is stored base64: decode it in the same expression.
- Q5 is yes: Listing's holder reads the person's enquiry ids and calls `discardMentioning()` **before**
  deleting the enquiries (the enquiry mail carries `/enquiries/{id}`).
- `UserRepository::erase(User)` deletes `prelaunch_signup`, both challenge tables, then the account, in one
  transaction. Q1–Q4: no.
- `QueuedMailTest` replaces `MessengerBodyShapeTest`: it writes through the real transports.

## Domain layer

- Identity: `Port/PersonalDataHolder`; `Port/QueuedMail::discardTo(Email)`; `UserRepository::erase(User)`
  (deletes challenges then the account, D3); `User::assertErasable()` + `AdminAccountNotErasable` (I-31).

## Application layer

- `EraseUser(string $userId, string $confirmation)` + handler: find (404) → `assertErasable()` →
  confirmation equals `email()` (else `ErasureNotConfirmed`) → `foreach holders: eraseAllOf()` →
  `queuedMail->discardTo(email)` → `users->erase(user)`.

## Infrastructure layer

- Three holder adapters (D3), `DbalQueuedMail` (Identity), `DoctrineUserRepository::erase()` (DBAL deletes,
  then detach), tag + autoconfig in `services.yaml`.
- `UserAdminController::erase()` (`admin_user_erase`) + a "Delete account" form on the show page
  (email confirmation field, CSRF `erase-user-<id>`).

## Data & migrations

None. `prelaunch_signup` deletion is raw DBAL like its writer.

## Test plan

- Domain: I-31. Feature: `ErasureCompletenessTest` (AC-4, AC-5), `EraseUserTest` (AC-1…AC-3, AC-6, AC-7,
  AC-11), `ErasureOrderTest` (AC-8 with a throwing holder double — target the concrete service id +
  `disableReboot()`), `CategoryTreeLockTest` case (AC-9), `MessengerBodyShapeTest`, `IdentityIsolationTest`.

## Risks / open questions

- **Q1:** self-service deletion on `/account` (GDPR art. 17 by the person)? Lean: next slice, same handler.
- **Q2:** a confirmation mail to the erased address? Lean: no (it would itself be personal data in the queue
  after erasure).
- **Q3:** keep an anonymous count/date of erasures for accountability? Lean: no.
- **Q4:** log the erased user id at `warning` (reaches Sentry) as the operator's trace? Lean: no — the
  admin's flash and the request log suffice.
- **Q5:** also purge queued mail **from** the person (relay text) by scanning for their enquiry ids
  before deleting enquiries? Lean: yes if cheap — the enquiry mail body carries the enquiry id; decide at
  implement after reading `RelayForListing`'s message shape.
- **Risk:** the `LIKE` over `messenger_messages.body` is a seq scan — fine for a queue of hundreds.

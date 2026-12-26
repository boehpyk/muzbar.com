# ADR-0044: Erasure — Identity orchestrates through its own port, each context deletes what it holds, the account row last

- **Status:** Accepted
- **Date:** 2026-12-22
- **Established by** the `identity-erasure` slice ([spec](../specs/archive/identity-erasure/feature-spec.md);
  [plan](../specs/archive/identity-erasure/technical-plan.md) D1–D9; owner approved 2026-12-22 with Q1–Q5 at the
  planner's recommendation) — slice 3 of 3 of the admin work, after ADR-0042 and ADR-0043.
- **Amends** ADR-0009 (the erasure list becomes code plus a test), ADR-0010 (the queue is reached by
  content), ADR-0012 (its erasure specification is realised), ADR-0019 (one port, three adapters).

## Context

Eight ADRs put a table "on the erasure list"; nothing erased anything. There is no foreign key between
aggregates (ADR-0009), so deleting an account deletes only the account. ADR-0012 fixed two rules in
advance: challenge rows go before the account row, and retention windows do not apply.

## Decision

1. **A port, not an event.** Identity's Domain declares `PersonalDataHolder::eraseAllOf(UserId)`:
   *delete every row you keep about this person; idempotent*. Listing, Directory and Notification each
   implement it in their own `Infrastructure/<Context>/Integration/`, so a table name stays with its
   owner (ADR-0019 d.4). An event after deletion would leave data nobody can find again if a listener
   failed; an event before it would be a call list pretending to be decoupled.
2. **The adapters are set-based SQL.** An aggregate governs its transitions, not its non-existence
   (ADR-0012). What can be wrong is the selection and its order, and that is what the tests cover.
3. **Delete what is found through a row before that row.** Attribute values before listings; relay mail
   (found by enquiry id) before enquiries; everything before the account.
4. **No transaction across contexts; the account row is the commit point, deleted last.** Each holder
   commits alone. A crash leaves an account with less data, and running the erase again finishes it.
   This is ADR-0009 decision 5's rule with one more answer.
5. **I-31: an account holding `ROLE_ADMIN` cannot be erased** (`User::assertErasable()`). That covers
   "not yourself" and "never the last admin". Revoke the role on the console first.
6. **Queued mail is found by content, through a port** (`QueuedMail`). `discardNaming(Email)` removes
   every `messenger_messages` row, `failed` included, that names the address **as recipient or as
   `Reply-To`**: a relayed answer carries the seller's address, so erasing a seller also removes answers
   still queued to buyers. Listing's holder calls `discardMentioning()` with its enquiry ids, which
   removes the text the person wrote that is queued to somebody else. The address is matched as
   Messenger's serialised, **slash-escaped** token (`s:15:\"ann@example.com\"`), so `xann@…` is not
   `ann@…` and `o'brien@…` is found; matching is `strpos()`, so there are no wildcards to escape.
   **The table holds more than mail:** `MatchSearchAlerts` carries the seller's id and can sit in `failed`
   forever, so the handler also calls `discardMentioning()` with the person's id (found by `/verify`).
7. **Completeness is a test, not a list.** `ErasureCompletenessTest` scans every row of every table in
   `public` after an erase. A scan alone is vacuous for a new table, because the fixture has no row in
   it. So every table must also be **classified**: either the fixture person was found in it *before*
   the erase, or it is on a short commented list of tables that hold no person. A new table is red
   until someone decides. **Its limit:** it classifies tables, not message types. A new Messenger message
   carrying a personal id is found only if it is queued in the fixture.
8. **No event, no mail, no record, no log line.** Keeping a register of erased people is keeping data
   about them.

## Consequences

- **Positive:** one action answers a deletion request; a forgotten table is a failing test.
- **Negative / residuals — erasure does not reach:** `pg_dump` backups until rotated; Sentry (scrubbed)
  and container logs until they age out; mail already delivered; another member's alert notice naming a
  deleted listing id; an alert mail already queued to another member that quotes a deleted listing's
  title. A request or worker job already in flight may write a row behind the erase; a re-run
  answers 404 once the account is gone, so such an orphan needs a hand delete (`ponytail:` accepted at
  this traffic). It is not harmless: an orphaned published listing makes every renewal-reminder run abort
  when it falls due, and an orphaned alert fails each matching publish. The orphan query is in
  docs/infrastructure.md §*GDPR erasure*.
- **Rotating Messenger's serializer breaks decision 6 silently in production** — `QueuedMailTest` writes
  through the real transports, so it fails first.
- Not built: self-service deletion on `/account`. It would call the same handler and is the next slice
  if wanted.

### Amendment, 2026-12-25: a late listing save leaves no values (`admin-delete-listing`)

A seller's save that loaded a listing before an erase and wrote after it used to insert attribute values for a
listing that was gone. `DoctrineListingRepository::save()` now refuses it (ADR-0042 amendment, 4). The other
orphans under *Consequences* are unchanged.

### Amendment, 2026-12-25 — files are not rows ([ADR-0046](./0046-images-files-in-a-volume-behind-a-port-per-context-processed-by-gd-in-the-request.md))

`ErasureCompletenessTest` sees tables, not files. Article pictures belong to no person, so nothing changes yet;
the first context that stores a member's picture must delete its files in its own `PersonalDataHolder`, and must
add its own test, because the completeness test will not ask for it.

### Amendment, 2026-12-26 — Listing's holder deletes files, before the rows ([ADR-0047](./0047-listing-photos-values-on-the-listing-changed-under-a-row-lock-erasure-deletes-files-first.md))

The case foreseen on 2026-12-25 has arrived. `ListingPersonalData` locks the person's listings, deletes their photos'
files, and then the rows: decision 3 applied to a second store. ADR-0046 decision 7 says the opposite for every other
write; here the row is the only way to find the files, and a crash must leave something a second run can finish.
A file that cannot be deleted is logged and left to the sweep. This has its own test, because
`ErasureCompletenessTest` cannot see files. **Not reached:** media archives, as with database dumps. After restoring
one, erase again; the sweep then takes the files.

### Amendment, 2026-12-26 — Directory's holder deletes files first too (`place-photos`)

`DirectoryPersonalData` was one `DELETE`. It becomes one transaction, as in Listing and for the same reason: lock the
person's places, delete their photos' files, then the rows. It has its own test.

**One more residual of a request in flight:** an upload that has loaded the place but not yet written it waits for the
erasure, then matches no row and is answered as a conflict. A conflict does not discard files (ADR-0036, amendment of the
same day), so its two files wait for the sweep, up to 8 days. The window is milliseconds, and their URL was never shown
to anyone. An upload still decoding finds no place and discards its own files; one that has written but not committed is
waited for, and its photo is deleted with the rest.

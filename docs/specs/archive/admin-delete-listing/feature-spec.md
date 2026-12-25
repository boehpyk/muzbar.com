# Feature Spec: admin-delete-listing

> The *what & why*. Disposable: it dies once the feature ships. Must not contradict the
> [Constitution](../../../constitution.md) or an accepted ADR.

- **Feature:** `admin-delete-listing`: an admin deletes one listing for good, whatever its status
- **Bounded context(s):** `Listing`. Its adapter also uses Identity's existing `QueuedMail` port, as
  `ListingPersonalData` already does.
- **Governing ADRs:** 0012 (deletion bypasses no rule), 0019 (`holdSteady()`), 0042 (moderation, gets an
  amendment), 0044 (delete what is found through a row before that row)
- **Status:** Approved by the owner 2026-12-25
- **Date:** 2026-12-25

## Why

Nothing can delete a single listing. An admin can take one down, but not a draft; a seller can withdraw one;
only erasing the whole account removes it. A category cannot be deleted while any listing uses it, in any
status (C-23). So two "Test" listings in production keep "Drive" and "Guitar effects" alive for ever.

## Ubiquitous language

| Term | Means | Not to be confused with |
|---|---|---|
| **Delete** (a listing) | The listing and everything kept about it is gone. No undo. | *Take down*: hidden, kept, can be reinstated. *Withdraw*: the seller hides it. *Erase*: a person and all they own. |
| **Confirmation** | The listing's title, typed by the admin. | the CSRF token |

## User story

As the **admin**, I want to delete a listing from its admin page, so that test data, spam and content I must
remove by law does not stay in the database or block deleting a category.

## In scope

- "Delete listing" on `/admin/listings/{id}`, for **every** status: draft, published, expired, withdrawn, taken down.
- Deleted with it: its details (attribute values), its search text, every enquiry about it, and every queued or
  `failed` message that mentions its id.
- A warning on the page when buyers have written about it, and when any of those enquiries is reported as spam.

## Non-goals

- No delete for sellers, no bulk delete, no button in the list, no undo, no grace period.
- No mail to the seller or to buyers, no record of who deleted what (as with take-down, ADR-0042 D4, D5).
- No refusal because of reported enquiries: the page warns, the admin decides.
- No delete for places. Same need, separate slice if it comes up.
- No reach into backups, logs or mail already delivered. Links in delivered mail become 404s.

## Acceptance criteria

- [x] **AC-1 (every status)**: deleting a draft, a published, an expired, a withdrawn and a taken-down listing
      each succeeds: 303 to `/admin/listings` with the flash "Listing deleted.".
- [x] **AC-2 (all of it)**: afterwards no row in `listing_listing`, `listing_attribute_value`,
      `search_listing_text` or `listing_enquiry` carries its id. Queued **and** `failed` messages that mention
      it are gone: the enquiry mail, the answer mail, an alert mail, and `MatchSearchAlerts`.
- [x] **AC-3 (nothing else)**: another listing of the same seller with the **same title**, its details, its
      enquiry and its queued mail all survive. So do the seller's account and contact handles.
- [x] **AC-4 (gone from the site)**: its public page is the usual 404, `/browse` and text search no longer
      find it, and its enquiry pages are 404 for the seller.
- [x] **AC-5 (confirmation)**: the typed title must match, ignoring spaces at the ends and treating any run of
      spaces as one (a browser shows two spaces as one, so a copied title must work). Upper and lower case
      matter. Otherwise 422 with "Type the listing's title to confirm." and **nothing** deleted: listing,
      details, enquiries and queued mail are all counted. A missing or non-string field is the same 422.
- [x] **AC-6 (warning)**: with 3 enquiries, 1 of them reported, the page says "3 enquiries from buyers will be
      deleted too, including 1 reported as spam. The report will be lost." With none, no such line. The page
      stays **one** statement.
- [x] **AC-7 (admin wall)**: POST only, under `/admin`. Anonymous goes to `/login`, a non-admin gets 403. A bad
      CSRF token is the same 403 for every id, before any lookup. An unknown id is 404, and so is a second
      delete of the same listing (a double click).
- [x] **AC-8 (a seller saving at the same moment)**: a seller's save that loaded the listing before the delete
      and writes after it leaves **no** attribute values behind and answers 404, not 500. A save that commits
      while the delete waits is deleted with it.
- [x] **AC-9 (inside the lock)**: the delete runs inside `Categories::holdSteady()`, in one transaction: a
      failure on the last statement leaves everything in place.
- [x] **AC-10 (the point of it)**: a category whose only listing is deleted can then be deleted, and so can an
      attribute that only that listing used.
- [x] **AC-11 (quiet)**: no mail is sent, no event recorded, and the title is never logged.
- [x] **AC-12 (the tests bite)**: every mutation below fails at least one test, except (b).

| # | Mutation | Caught by |
|---|---|---|
| (a) | the confirmation is not checked | AC-5 |
| (b) | the confirmation is checked after deleting | equivalent: the refusal rolls the transaction back, so nothing is lost |
| (c) | runs of spaces are not treated as one | AC-5 |
| (d) | attribute values are left behind | AC-2, AC-10 |
| (e) | enquiries are left behind | AC-2 |
| (f) | queued messages are left, or the `failed` queue is skipped | AC-2 |
| (g) | deletes by seller or by title, not by id | AC-3 |
| (h) | only published listings can be deleted | AC-1 |
| (i) | the save's "row is gone" check is removed | AC-8 |
| (j) | the listing row is not locked first | AC-8 |
| (k) | the delete runs outside `holdSteady()` | AC-9 |
| (l) | CSRF is checked after the lookup, or not at all | AC-7 |

## Failure contract

| Condition | Expected behaviour |
|---|---|
| Bad CSRF token | 403, before the lookup |
| Unknown, malformed or already deleted id | 404 |
| Wrong, blank or missing confirmation | 422, page shown again with the error, nothing deleted |
| Database error half-way | 500, everything rolled back, nothing deleted |
| A buyer's enquiry that loaded the listing before the delete and saves after it | an enquiry without a listing stays, and its mail may go out. Accepted: harmless and very rare |
| A renewal reminder already queued | still goes out. It names the title, not the id, so it is not found. Accepted |

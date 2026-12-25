# Technical Plan: admin-delete-listing

> The *how*. Disposable. Approved with the feature spec, before any code.

## Decisions

| # | Decision | Why |
|---|---|---|
| D1 | **No Domain rule and no `Listing::delete()`** | Deleting has no state in which it is refused (ADR-0012: an aggregate governs its transitions, not its non-existence). Editorial's `assertDeletable()` exists because there deletion does have a rule |
| D2 | **The confirmation is checked in the handler**, before the first delete | The same place as `EraseUserHandler`; a second caller cannot skip it |
| D3 | **One port method, `ListingRepository::remove(ListingId)`**, not a new port | The listing and what hangs off it leave together. Splitting it would let a caller forget a table |
| D4 | **Queued messages are found by the listing's id alone** | Every relay and alert mail links to the listing, and `MatchSearchAlerts` carries its id. No need to collect enquiry ids as erasure does |
| D5 | **Lock the row, then delete** | A save in progress holds `FOR UPDATE` and may have inserted new values. Without waiting for it first, those values would be missed |
| D6 | **`writeValues()` refuses when its `FOR UPDATE` finds no row** (`ListingNotFound`) | Otherwise a late save inserts values for a listing that is gone. They would count as "in use" for ever (C-25, C-26) and nothing in the admin could clear them. It also refuses a late save after an account erasure |
| D7 | **ADR-0042 gets an amendment, no new ADR** | It extends moderation and changes no decision |

## Domain

- `Port/ListingRepository::remove(ListingId $id): void`. Docblock: call inside `holdSteady()`; an absent row
  throws `ListingNotFound`.
- `Exception/ListingDeletionNotConfirmed`, message "Type the listing's title to confirm.".

## Application

- `Command/DeleteListing(string $listingId, string $confirmation)`.
- `Handler/DeleteListingHandler`, everything inside `holdSteady()`: `get()` → compare titles → `remove()`.
  Comparison: trim, then `preg_replace('/\s+/u', ' ', …)` on both sides, then `===`. Invalid UTF-8 makes
  `preg_replace` return null, which counts as "not confirmed". A malformed id is `ListingNotFound`.

## Infrastructure

- **`DoctrineListingRepository::remove()`**, in this order:
  1. `SELECT 1 … FOR UPDATE`; no row → `ListingNotFound`
  2. `QueuedMail::discardMentioning($id)`
  3. delete `listing_enquiry` by `listing_id`
  4. delete `listing_attribute_value` by `listing_id`
  5. delete `listing_listing`. `search_listing_text` follows by its own cascade (ADR-0025)
  6. detach the loaded entity
- **`writeValues()`**: the `FOR UPDATE` becomes a `fetchOne()`; `false` → `ListingNotFound` (D6). The three seller
  routes already turn that into a 404. A new listing is safe: its row was inserted by the flush just before.
- **`DbalAdminListings::find()`**: two scalar subselects, `enquiries` and `reported`. Still one statement.
- **`ListingAdminController::delete()`**: `POST /admin/listings/{id}/delete`, `admin_listing_delete`, token
  `delete-listing-{id}` checked first. The confirmation is read with `request->all()` and an `is_string()` check.
  On 422 it renders `show` again through a private method shared with `show()`.
- **`listing/admin/show.html.twig`**: a "Delete listing" section, modelled on "Delete account": what goes, the
  warning, a labelled text field with `autocomplete="off"`, the error tied to it with `aria-describedby`.
- **DI:** autowired. **Migration:** none. **Deploy:** no steps.

## Test plan

- **Handler and repository (real database):** AC-1, 2, 3, 5, 9, 10. Queued mail is written through the real
  transports, as `QueuedMailTest` does.
- **HTTP:** AC-1, 4, 5, 6, 7, 11.
- **AC-8:** load the listing through the repository, delete its rows with raw SQL, then `save()`: expect
  `ListingNotFound` and no values. For the lock, record the statements and assert that `FOR UPDATE` comes
  before the first delete. A true two-connection race cannot run under DAMA.
- **AC-9:** the recording `Categories` double, as in `CategoryTreeLockTest`.

- Two test doubles implement `ListingRepository` (`StaleReadListingRepository`, `ObservedListingRepository`)
  and need the new method.

## Risks

1. **It cannot be undone.** The guards are the typed title and a line on the page: "To hide it instead, use
   Take down" (shown when Take down is possible).
2. **Two listings can share a title** (both of ours are "Test"), so the title does not prove which one it is.
   The page shows status, category and dates above the form.
3. **A new table keyed by `listing_id`** must be added to `remove()`. AC-2's test therefore finds tables with a
   `listing_id` column from `information_schema`, so a new one fails the test. `notification_alert_notice` is
   exempt by name: it only remembers "this member was already told about this listing", and ADR-0044 already
   accepts such leftovers.

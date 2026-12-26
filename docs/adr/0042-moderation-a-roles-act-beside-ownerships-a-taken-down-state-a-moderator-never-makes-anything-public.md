# ADR-0042: Moderation — a role's act beside ownership's, a `TakenDown` state the owner cannot leave, and a moderator never makes anything public

- **Status:** Accepted
- **Date:** 2026-12-21
- **Established by** the `admin-moderation` slice ([spec](../specs/archive/admin-moderation/feature-spec.md);
  [plan](../specs/archive/admin-moderation/technical-plan.md) D1–D9; owner approved 2026-12-21 with every
  open question at the planner's lean) — slice 1 of 3 of the admin work (`admin-users`, `identity-erasure` follow).
- **Amends** ADR-0005 (a role permission for moderation acts), ADR-0019 (an admin write of a
  `Listing` is a claim), ADR-0021 and ADR-0036 (each lifecycle gains a state — still copied, not
  shared), ADR-0006 (two `@source` lines) — see the dated 2026-12-21 amendments at the foot of each.
- **Applied, not amended:** ADR-0031 (L-30 unchanged: `TakenDown` is simply not `Published`),
  ADR-0032 (the claim shape), ADR-0007 (persistence conventions).

## Context

The owner wants admin pages for places and listings: browse every one, inspect it, and pull one off
the site. Forces:

- **The repo's only permission so far is ownership** (ADR-0005 amendment 2026-12-07): the aggregate
  checks "is this your listing" (L-6, D-2). A moderator is not the owner, and Identity's role
  vocabulary must not leak into Listing or Directory.
- **An owner's withdraw is undoable by the owner** — one click on "Save and publish". A moderator's
  pull that the owner can undo is a suggestion, not moderation.
- **Publishing a listing is a gate and a new life** (L-2/L-9/L-13, L-29) and fires `ListingPublished`
  → alert mail on the seller's behalf. Those are the seller's decisions.
- **Listing has no `version`**: `save()` rewrites every attribute value from the loaded copy, so a
  write by anyone but the seller can revert the seller's concurrent edit (the ADR-0032 lesson).
  `ServiceProvider` has one (ADR-0036 d.10).
- **One admin today**, console-minted (ADR-0005 amendment 2026-11-14).

## Decision

1. **A moderator's act is its own method with no owner check; the role is checked at the door.**
   `Listing::takeDown()`/`reinstate()` and `ServiceProvider::takeDown()`/`reinstate()` take no
   `SellerId`/`OwnerId`. *Relationship permission lives in the model, role permission at the edge*
   (`#[IsGranted('ROLE_ADMIN')]` + `^/admin(/|$)`, ADR-0005's two locks). The commands carry no user id.
2. **`TakenDown` is a fourth status, and the owner cannot leave it.** L-36/D-23: from `Published`
   (live or expired) or `Withdrawn`; a draft is refused (never public); a repeat is a no-op.
   L-37/D-24: the owner's `publish()` refuses (`ListingTakenDown`/`ServiceProviderTakenDown`, right
   after the ownership check), `withdraw()` is a **no-op** (it must not launder the status into
   `Withdrawn`), `renew()` already refuses; `revise()` and room writes are allowed and keep the status.
   L-38/D-25: reinstate is `TakenDown → Withdrawn`. Both methods return `bool` (changed or not) so a
   no-op writes nothing. `taken_down` fits the existing `varchar(16)`.
3. **A moderator never makes anything public.** No route, button or method publishes on a
   moderator's behalf; reinstate goes to `Withdrawn` and the owner decides.
4. **Audit trail: *when* only.** `taken_down_at`, null exactly when never taken down, set by
   `takeDown()` only, **kept by reinstate**. No *who* while there is one admin. `ponytail:` add
   `taken_down_by` **before a second `ROLE_ADMIN` is granted**.
5. **No domain event, no owner mail, no reason field** (ADR-0008: an event waits for its first
   listener). The owner sees "Taken down by a moderator" on their own page. Follow-up `moderation-notice`.
6. **The listing write is a claim, never `save()`**: `ListingRepository::saveModeration(Listing,
   ListingStatus $from)` = `UPDATE listing_listing SET status, taken_down_at WHERE id AND status =
   :from`, `rowCount() === 1`, then detach — inside `holdSteady()` (ADR-0019 d.5). `false` = the
   status moved since the load: nothing written, the moderator is told. **Known ceiling**
   (`ponytail:`): a seller's `withdraw()`/`publish()` loaded before the take-down and flushed after
   it writes its status over `taken_down` — one request's window, but it is **the one path by
   which an owner can undo a take-down** (a seller's publish turns it live again), which breaks
   this ADR's headline invariant. The fix is a `version` on `listing_listing` (or a row lock on
   load); do it before moderation sees real volume.
7. **The place write is an ordinary flush under the `version`**; the admin controller answers
   `OptimisticLockException` with a 303 + flash, unlogged (ADR-0036's "every write path catches it").
8. **Admin reads are new methods on each context's own read model** (`DbalPlaces::forAdmin()`/
   `findForAdmin()`, a new `DbalAdminListings`), one statement each, the only reads that select
   `owner_id`/`seller_id` for display — **as ids, never emails**. The admin place page applies the
   public consent rule to handles (`CASE WHEN *_shown`): moderation judges what is or was public.
9. **No `MAX_PAGE` on admin lists** (the admin is trusted): `page` 1…10 000, else 1. No index.

## Alternatives

- **An `Actor` VO (`Seller | Moderator`) passed to `withdraw()`** — puts Identity's role vocabulary
  into two contexts, branches every existing call site, and blurs D1's lesson.
- **Reuse `withdraw()` with the owner id read from the row** — a lie in the code ("the owner withdrew
  it") and undoable by the owner.
- **Admin withdraw = plain `Withdrawn`** (smallest model) — moderation becomes advisory until bans
  exist. Offered to the owner (Q1), declined.
- **A `withdrawn_by_moderator` flag beside `Withdrawn`** — a status spread over two columns.
- **Reinstate to `Published`** — skips the seller's gate, starts a new 30-day life and mails alert
  subscribers on the seller's behalf.
- **`save()` the moderated listing** — reverts a seller's Details edit committed between load and write.

## Consequences

- Easy: the owner side needs no new route — `publish()` and `withdraw()` already guard it; the UI
  only hides "Save and publish" and shows a label. Every public reader already filters
  `status = 'published'`, so `TakenDown` is non-public everywhere with no SQL change (Search's one
  fragment, alerts, reminders, `/places`).
- Catalog's guards (C-23…C-26) stay status-blind and so count taken-down listings — a reinstated
  listing can be published again and must still be on a leaf.
- Watch: the D6 seller race; a second admin (add `taken_down_by` first); "simplifying" reinstate to
  `Published` (mutation (h)); a new owner write path that forgets L-37.
- **Migrate before or with the code** (`Version20261221120000`, `taken_down_at` on both tables).

### Amendment, 2026-12-25: an admin may delete a listing for good (`admin-delete-listing`)

Take-down hides; nothing could remove. A draft could not even be taken down, and a category stays undeletable
while any listing uses it (C-23), so test data kept categories alive for ever.

1. **`DeleteListing` works in every status and has no aggregate method.** Nothing about a listing refuses it,
   and an aggregate does not govern its own non-existence (ADR-0012). The handler asks for the **title typed
   as confirmation**, comparing runs of spaces as one, because that is how a browser shows and copies them.
2. **`ListingRepository::remove()` takes everything found through the listing**: values, enquiries (spam reports
   included; the page warns) and every waiting or `failed` message that mentions its id. Search text cascades.
3. **It locks the row first.** A seller's save in progress may have inserted values this transaction cannot see yet.
4. **`save()` refuses a listing deleted since it was loaded** (`ListingNotFound`, a 404). Doctrine updates no row
   and says nothing, and the values it then inserted would count as "in use" for good (C-25, C-26).
5. **Take-down stays the moderation tool.** As there: no event, no mail, no record of who.
6. **Accepted:** a renewal reminder already queued names the title, not the id, and still goes out; an enquiry
   racing the delete may leave a row without a listing.

### Amendment, 2026-12-26 — a moderator removes a single photo ([ADR-0047](./0047-listing-photos-values-on-the-listing-changed-under-a-row-lock-erasure-deletes-files-first.md))

1. **`Listing::removePhotoAsModerator()` takes no `SellerId`** (decision 1) and works in every status. Unlike a
   take-down it accepts a draft: a draft was never public, but its files are, to whoever has the URL.
2. **Decision 3 holds.** The photo that becomes the cover was already on the page. There is no way to add or reorder.
3. **Not recorded, and the seller is not told**, as with deleting a listing.
4. **Take-down hides the page and keeps the files.** To take a picture off the site, remove the photo too.
5. **Decision 6's gap has a cheap fix now**: the seller's `withdraw()` and `publish()` handlers could load with
   `getLocked()`, with no `version` column. Not done yet.
6. **`DeleteListing` loads with `getLocked()`** and discards the photos' files after the commit.

### Amendment, 2026-12-26 — a moderator removes a single photo of a place (`place-photos`)

The amendment above, copied into Directory (D-28, [ADR-0036](./0036-directory-context-service-provider-copied-lifecycle-geopoint-two-doubles-tick-guarded-by-version.md)): `ServiceProvider::removePhotoAsModerator()`
takes no `OwnerId`, works in every status, drafts included, and can neither add nor reorder. Not recorded, and the
owner is not told. Take-down keeps the files here too. One difference: the write is decision 7's ordinary flush under
the `version`, so a conflict is a 303 with a flash, and no file is deleted.

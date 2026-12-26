# ADR-0047: Listing photos — values on the listing, changed under a row lock; erasure deletes files first

- **Status:** Accepted
- **Date:** 2026-12-26
- **Established by** the `listing-photos` slice ([spec](../specs/listing-photos/feature-spec.md);
  [plan](../specs/listing-photos/technical-plan.md) D1–D14; owner approved 2026-12-26 with Q1–Q3 at their
  defaults) — Phase 3 items 5d and 5e.
- **Amends** ADR-0019 (a listing may be read under a row lock), ADR-0042 (a moderator removes a photo),
  ADR-0044 (files in a holder) and ADR-0046 (its decision 7 gains an exception).
- **Applied, not amended:** ADR-0017 (part or aggregate), ADR-0023 (Search only reads), ADR-0008 (no event
  without a listener).

## Context

A seller shows up to five photos of the gear; the first is the cover. ADR-0046 settled where files live and how
they are made. Open were the shape inside `Listing`, and what happens when two requests meet:

- **Two uploads at once are normal**, and each may see four photos and add a fifth.
- **Photos have other writers around them**: the seller's form, a moderator, the reminder job, an erasure. Most
  load a listing without excluding the others (ADR-0042 decision 6).
- **A list rewritten from an old copy names files that are gone**, and there is no original to repair it from.
- **These files belong to a person**, so ADR-0044 applies to them.

## Decision

1. **Photos are values of `Listing`, in one `jsonb` column.** ADR-0017's test: nothing points at a photo, there are
   at most five, and a new upload is a new key, so a photo never changes while staying itself. That last point is
   the difference from a room (ADR-0037), which needs an id. `Photos` holds the limit, the distinct keys and "the
   first is the cover" (L-39). `photos jsonb NOT NULL DEFAULT '[]'`; the default stays, so that the previous image
   can still insert. The keys `key`, `width` and `height` are frozen, because SQL names `key`.
2. **A photo is changed under a row lock, on a fresh read, writing one column.** `ListingRepository::getLocked()`
   takes the lock and *then* reads; `savePhotos()` updates `photos` alone. Both run inside `holdSteady()`, which is
   the transaction; the lock order is always tree lock, then row.
   - *Why a lock.* A `version` would refuse the second upload after its seller had waited for it, and a
     compare-and-set would need a retry. A lock makes it wait some milliseconds and then decide on the true count.
   - *The lock protects only what is read after it.* Doctrine's identity map returns an already loaded listing as
     the old copy, and even a locking `find()` returns it when the row has been **deleted**. So `getLocked()` first
     locks the row in SQL, which notices a missing one, and then does a locking `find()`, which refreshes the object.
   - *An ordinary `save()` cannot revert photos*, however old its copy, because Doctrine writes only fields whose
     value was replaced. This holds while `$photos` is replaced and never mutated, and only the photo methods assign it.
3. **Files are written before the lock and discarded after the commit.** Decoding takes over a second, so no
   transaction is open during it. A **refused** add discards its own new files: a domain refusal proves that nothing
   was committed. Any other failure proves nothing, so those files are left to the sweep.
4. **An erasure deletes the files first, then the rows**, against ADR-0046 decision 7 and on purpose. ADR-0044
   decision 3 wins here: what is found through a row goes before that row. With the row gone first, a crash would
   leave a person's photos public for up to eight days, and a second run could not find them. With the files first,
   the leftover is a broken picture on a listing about to disappear, and running it again finishes.
5. **The seller changes photos in every status, and nothing else moves** (L-40): no status, date, reminder mark or
   search text, no publish gate, no event. **A moderator may remove one photo, in every status**, drafts included,
   because a draft's files are public to whoever has the URL; a moderator can neither add nor reorder (L-41). The
   removal is **not recorded and nobody is told**, as with deleting a listing.
6. **`/browse` shows the cover** (S-23). Search reads `photos->0` in the statement that already reads the hits, and
   hands it out as its own small `Cover`, never Listing's `Photo`. It does not filter, order or count.

## Alternatives

- **A `listing_photo` table, or photos as aggregates.** A delete rule, an erasure entry, a hydration listener and a
  second read per page, for a query nobody makes.
- **A `version` on `listing_listing`.** It would also touch every other writer of a listing. Rejected for photos (decision 2).
- **`save()` under the lock.** Correct, but it rewrites every attribute value for nothing and makes an exception to
  "never `save()` a moderated listing".
- **A cover flag.** Two photos could carry it, or none. A position cannot be wrong.
- **Discarding inside the transaction.** A rollback would bring back a photo whose files are gone.
- **A second statement for the covers on `/browse`.** Not needed unless the benchmark says so (ADR-0026).

## Consequences

- **This is the third way to protect one row**, and each has its case: a `version` when the second writer should be
  told (rooms), a compare-and-set when it should give up (reminder, moderation), a lock when it should queue.
- **`getLocked()` is the cheap fix for ADR-0042 decision 6's known gap** (a seller's withdraw or publish overwriting
  a take-down): the seller's handlers would load with it. Not done in this slice.
- **A photo of a withdrawn or taken-down listing stays reachable by its URL.** A moderator must remove the photo too.
- Attribute values and photos are now stored differently. Search joins the first by option id; nothing queries the second.
- Rows of `listing_listing` grow by up to about 0.4 KB (an estimate), so the search benchmark has to be seeded with photos.
- `photos` joins the columns to look for in `Infrastructure/Search/` before a rename.
- **Migrate before or with the code.** Rolling the migration back drops every reference to the files.

### Amendment, 2026-12-26 — places have photos too, guarded by their `version` (`place-photos`)

`ServiceProvider` gets the same photos with another guard ([ADR-0036](./0036-directory-context-service-provider-copied-lifecycle-geopoint-two-doubles-tick-guarded-by-version.md), amendment of the
same day). Decisions 1, 3, 4 and 5 apply there, copied and not shared. **Decision 2 does not, and both are right:**

| | Listing: row lock | Place: `version` |
|---|---|---|
| Already on the row | No `version`; adding one would touch every other writer | A `version` since the first slice, and every writer answers a conflict |
| A lock would need | Nothing new: `holdSteady()` is a transaction | A transactional port Directory does not have, and a second mechanism on one row |
| Two overlapping uploads | The second waits | The second is refused only if it loaded before the first saved, and its owner tries again |

1. **The refusal decision 2 feared is rare, because of where the row is read**: after the files are stored, not before.
2. **A conflict does not discard the new files**, although nothing was usually committed (decision 3's "any other
   failure proves nothing"): Doctrine throws the same exception for a failed `COMMIT`.
3. **Making the current cover the cover again returns the same object there** and a new one here. Here that costs one
   harmless `UPDATE`; there it would bump the `version` and refuse somebody's save.
4. **Both contexts share one upload limit**, 100 per member per 24 hours, so the limiter is renamed from
   `listing_photo_upload` to `photo_upload`. It protects the processor and the disk of one box, not a context.

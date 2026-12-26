<?php

declare(strict_types=1);

namespace App\Domain\Listing\Port;

use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\ListingStatus;

/**
 * The collection of Listings. Call `get()` and `save()` inside `Categories::holdSteady()`, together
 * with the `statusOf()` read the write is decided on (ADR-0019 decision 5).
 */
interface ListingRepository
{
    /** Mints the identity for a Listing that does not exist yet (UUIDv7 in the adapter). */
    public function nextIdentity(): ListingId;

    /**
     * @throws ListingNotFound
     */
    public function get(ListingId $id): Listing;

    /**
     * Locks the listing's row until the transaction ends, **then** reads it, so what the caller decides
     * on stays true until it commits; a second caller waits (ADR-0047 decision 2). Call it inside
     * `Categories::holdSteady()`: that is the transaction.
     *
     * A listing already loaded in this request is refreshed, never returned as the old copy: a lock
     * protects only what is read after it.
     *
     * @throws ListingNotFound also when it was loaded earlier and has been deleted since
     */
    public function getLocked(ListingId $id): Listing;

    /**
     * Persists the aggregate, new or changed. Never for a renewal reminder — see `saveRenewalReminder()` —
     * never for a moderator's act — see `saveModeration()` — and never for photos — see `savePhotos()`.
     *
     * @throws ListingNotFound deleted since it was loaded
     */
    public function save(Listing $listing): void;

    /**
     * Persists **only** the photos of a listing obtained from `getLocked()` in the same transaction.
     * Writes nothing else and leaves no pending change behind for a later flush.
     *
     * No compare-and-set like `saveModeration()`: the row lock already makes the list written the list
     * read (L-42). Not `save()`, which would rewrite every attribute value for nothing.
     */
    public function savePhotos(Listing $listing): void;

    /**
     * The listings due for a renewal reminder at `$now` (L-32, plan D9): published, live at `$now`
     * (`expiresAt ≥ $now` — the fourth copy of L-30, ADR-0031), `expiresAt ≤ $dueBy`, and not yet
     * reminded for that `expiresAt`. Soonest expiry first, then id; at most `$limit`. `$now` is the
     * `Clock`'s, bound as a parameter — never the database's clock. Reads without a lock: the claim
     * re-checks the facts (`saveRenewalReminder()`).
     *
     * @param \DateTimeImmutable $dueBy `Listing::renewalReminderDueBy($now)`
     * @param int                $limit at least 1
     *
     * @return list<ListingId>
     */
    public function dueForRenewalReminder(\DateTimeImmutable $now, \DateTimeImmutable $dueBy, int $limit): array;

    /**
     * How many listings `dueForRenewalReminder($now, $dueBy, …)` would select, unbounded — the
     * health signal's `overdue` count when `$dueBy` is moved back by a grace (plan D9).
     */
    public function countDueForRenewalReminder(\DateTimeImmutable $now, \DateTimeImmutable $dueBy): int;

    /**
     * Persists **only** the renewal-reminder mark that `Listing::remindToRenew()` just recorded, as a
     * compare-and-set (plan D5): written iff the row is still published, its `expiresAt` still equals
     * the mark, and it is not marked for that `expiresAt` yet. True = claimed, send the reminder;
     * false = the facts moved since the load (a renew, a withdraw, another run's claim), send nothing.
     * Writes nothing else and leaves no pending change behind for a later flush.
     *
     * **Never `save()` a listing for a reminder**: the job's load does not exclude the seller, and
     * `save()` deletes and re-inserts every attribute value from the loaded copy, reverting a Details
     * edit committed in between. Call inside `Categories::holdSteady()`, like every Listing write (ADR-0019 d.5).
     */
    public function saveRenewalReminder(Listing $listing): bool;

    /**
     * Persists **only** the status and `takenDownAt` that `Listing::takeDown()` / `reinstate()` just
     * changed, as a compare-and-set on the status the moderator loaded (ADR-0042 D6): written iff the
     * row's status still equals `$from`. True = written; false = the status moved since the load (a
     * seller's withdraw or publish, another moderator tab) — nothing written, say so to the moderator.
     * Writes nothing else and leaves no pending change behind for a later flush.
     *
     * **Never `save()` a moderated listing**: the moderator's load does not exclude the seller, and
     * `save()` deletes and re-inserts every attribute value from the loaded copy, reverting a seller's
     * edit committed in between (the `saveRenewalReminder()` reason, again). Call inside
     * `Categories::holdSteady()`, like every Listing write (ADR-0019 d.5).
     *
     * ponytail: the opposite race stays open — a seller's `withdraw()`/`publish()` loaded before the
     * take-down and flushed after it writes its own status over `taken_down` (Listing has no `version`).
     * Window = one request; the cheap fix is `getLocked()` in the seller's handlers (ADR-0047), when it matters.
     */
    public function saveModeration(Listing $listing, ListingStatus $from): bool;

    /**
     * Deletes the listing for good, with everything kept about it: its values, its enquiries and every
     * waiting message that mentions it. Waits for a save in progress first, so nothing that save wrote
     * is left behind; a later `save()` of a loaded copy throws `ListingNotFound`. Call inside
     * `Categories::holdSteady()`, like every Listing write (ADR-0019 d.5).
     *
     * @throws ListingNotFound deleted since it was loaded
     */
    public function remove(Listing $listing): void;
}

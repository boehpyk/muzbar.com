<?php

declare(strict_types=1);

namespace App\Domain\Listing\Port;

use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\ValueObject\ListingId;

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

    /** Persists the aggregate, new or changed. Never for a renewal reminder — see `saveRenewalReminder()`. */
    public function save(Listing $listing): void;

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
}

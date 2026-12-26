<?php

declare(strict_types=1);

namespace App\Tests\Fixture;

use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\ListingStatus;

/**
 * Delegates to the real repository, except that the selection still returns the one listing and
 * `get()` hands back a copy loaded **before** the row moved — the race between a run's selection and
 * its claim (AC-8). The aggregate then decides on facts the database no longer has; only the claim's
 * compare-and-set can refuse.
 */
final readonly class StaleReadListingRepository implements ListingRepository
{
    public function __construct(
        private ListingRepository $inner,
        private Listing $stale,
    ) {
    }

    public function nextIdentity(): ListingId
    {
        return $this->inner->nextIdentity();
    }

    public function get(ListingId $id): Listing
    {
        return $id->equals($this->stale->id()) ? $this->stale : $this->inner->get($id);
    }

    public function getLocked(ListingId $id): Listing
    {
        return $this->inner->getLocked($id);
    }

    public function save(Listing $listing): void
    {
        $this->inner->save($listing);
    }

    public function savePhotos(Listing $listing): void
    {
        $this->inner->savePhotos($listing);
    }

    public function dueForRenewalReminder(\DateTimeImmutable $now, \DateTimeImmutable $dueBy, int $limit): array
    {
        return [$this->stale->id()];
    }

    public function countDueForRenewalReminder(\DateTimeImmutable $now, \DateTimeImmutable $dueBy): int
    {
        return $this->inner->countDueForRenewalReminder($now, $dueBy);
    }

    public function saveRenewalReminder(Listing $listing): bool
    {
        return $this->inner->saveRenewalReminder($listing);
    }

    public function saveModeration(Listing $listing, ListingStatus $from): bool
    {
        return $this->inner->saveModeration($listing, $from);
    }

    public function remove(Listing $listing): void
    {
        $this->inner->remove($listing);
    }
}

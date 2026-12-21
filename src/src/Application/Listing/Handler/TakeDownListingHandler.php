<?php

declare(strict_types=1);

namespace App\Application\Listing\Handler;

use App\Application\Listing\Command\TakeDownListing;
use App\Domain\Listing\Exception\InvalidListingId;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Shared\Port\Clock;

/**
 * A moderator takes a listing down (L-36, ADR-0042). Inside `holdSteady()` — every Listing write
 * (ADR-0019 d.5) — and persisted by the **claim**, never `save()` (D6): the load does not exclude the
 * seller, so a `save()` would revert a seller's edit committed between this load and this write.
 * A repeat is the aggregate's no-op: nothing is written. No event (D5).
 */
final readonly class TakeDownListingHandler
{
    public function __construct(
        private ListingRepository $listings,
        private Categories $categories,
        private Clock $clock,
    ) {
    }

    /**
     * @return bool false = overtaken: the status changed between the load and the write, nothing written
     *
     * @throws ListingNotFound                                   (incl. a malformed id)
     * @throws \App\Domain\Listing\Exception\ListingNotPublished L-36 (a draft)
     */
    public function __invoke(TakeDownListing $command): bool
    {
        return $this->categories->holdSteady(function () use ($command): bool {
            $listing = $this->listings->get(self::listingId($command->listingId));
            $from = $listing->status();

            if (!$listing->takeDown($this->clock->now())) {
                return true;
            }

            return $this->listings->saveModeration($listing, $from);
        });
    }

    /** A malformed listing id is a listing that does not exist (a tampered URL). */
    private static function listingId(string $value): ListingId
    {
        try {
            return ListingId::fromString($value);
        } catch (InvalidListingId $e) {
            throw ListingNotFound::withMalformedId($value, $e);
        }
    }
}

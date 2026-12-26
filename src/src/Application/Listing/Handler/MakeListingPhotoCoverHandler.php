<?php

declare(strict_types=1);

namespace App\Application\Listing\Handler;

use App\Application\Listing\Command\MakeListingPhotoCover;
use App\Domain\Listing\Exception\InvalidListingId;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\SellerId;

/**
 * The seller chooses the cover, in every status (L-40). Repeating it changes nothing.
 *
 * It rewrites the list without new files, so an old copy could name files another request has discarded
 * (L-42). Editorial guards that with a compare-and-set (`redescribeHeaderImage()`); here the row lock
 * does it: the list written is the list read.
 */
final readonly class MakeListingPhotoCoverHandler
{
    public function __construct(
        private ListingRepository $listings,
        private Categories $categories,
    ) {
    }

    /**
     * @throws ListingNotFound                               (incl. a malformed id)
     * @throws \App\Domain\Listing\Exception\InvalidSellerId
     * @throws \App\Domain\Listing\Exception\NotTheSeller    (L-6)
     * @throws \App\Domain\Listing\Exception\PhotoNotFound
     */
    public function __invoke(MakeListingPhotoCover $command): void
    {
        $this->categories->holdSteady(function () use ($command): void {
            $listing = $this->listings->getLocked(self::listingId($command->listingId));
            $listing->makeCover(SellerId::fromString($command->sellerId), $command->key);
            $this->listings->savePhotos($listing);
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

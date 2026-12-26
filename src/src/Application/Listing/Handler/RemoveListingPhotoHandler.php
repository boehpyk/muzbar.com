<?php

declare(strict_types=1);

namespace App\Application\Listing\Handler;

use App\Application\Listing\Command\RemoveListingPhoto;
use App\Domain\Listing\Exception\InvalidListingId;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\Port\PhotoFiles;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\Photo;
use App\Domain\Listing\ValueObject\SellerId;

/**
 * The seller removes a photo, in every status (L-40). One that has already gone is a no-op, so a
 * double-submit is harmless.
 */
final readonly class RemoveListingPhotoHandler
{
    public function __construct(
        private ListingRepository $listings,
        private Categories $categories,
        private PhotoFiles $files,
    ) {
    }

    /**
     * @throws ListingNotFound                               (incl. a malformed id)
     * @throws \App\Domain\Listing\Exception\InvalidSellerId
     * @throws \App\Domain\Listing\Exception\NotTheSeller    (L-6)
     */
    public function __invoke(RemoveListingPhoto $command): void
    {
        $removed = $this->categories->holdSteady(function () use ($command): ?Photo {
            $listing = $this->listings->getLocked(self::listingId($command->listingId));
            $removed = $listing->removePhoto(SellerId::fromString($command->sellerId), $command->key);

            if (null !== $removed) {
                $this->listings->savePhotos($listing);
            }

            return $removed;
        });

        // The row, then the files (M-4), and only after `holdSteady()` has returned: inside it the row is
        // written but not committed, and a rollback would bring back a photo whose files are gone. The
        // rule for events, for the same reason (ADR-0021 decision 5).
        if (null !== $removed) {
            $this->files->discard($removed);
        }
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

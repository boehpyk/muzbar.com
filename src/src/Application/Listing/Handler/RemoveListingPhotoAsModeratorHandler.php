<?php

declare(strict_types=1);

namespace App\Application\Listing\Handler;

use App\Application\Listing\Command\RemoveListingPhotoAsModerator;
use App\Domain\Listing\Exception\InvalidListingId;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\Port\PhotoFiles;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\Photo;

/**
 * A moderator removes a photo, in every status (L-41). `RemoveListingPhotoHandler` without a seller: the
 * role is checked at the door (ADR-0042 D1). A photo that has already gone is a no-op. Not recorded, and
 * nobody is told (ADR-0047 decision 5).
 */
final readonly class RemoveListingPhotoAsModeratorHandler
{
    public function __construct(
        private ListingRepository $listings,
        private Categories $categories,
        private PhotoFiles $files,
    ) {
    }

    /**
     * @throws ListingNotFound (incl. a malformed id)
     */
    public function __invoke(RemoveListingPhotoAsModerator $command): void
    {
        $removed = $this->categories->holdSteady(function () use ($command): ?Photo {
            $listing = $this->listings->getLocked(self::listingId($command->listingId));
            $removed = $listing->removePhotoAsModerator($command->key);

            if (null !== $removed) {
                $this->listings->savePhotos($listing);
            }

            return $removed;
        });

        // After the commit, never inside the closure; the reasons are in `RemoveListingPhotoHandler`.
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

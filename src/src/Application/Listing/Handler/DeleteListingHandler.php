<?php

declare(strict_types=1);

namespace App\Application\Listing\Handler;

use App\Application\Listing\Command\DeleteListing;
use App\Domain\Listing\Exception\InvalidListingId;
use App\Domain\Listing\Exception\ListingDeletionNotConfirmed;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\Port\PhotoFiles;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\Photos;

/**
 * Deletes a listing and everything kept about it, its photos' files included (ADR-0042 amendment). No
 * aggregate method: no status refuses it, and an aggregate does not govern its own non-existence
 * (ADR-0012). The confirmation is checked **here**, before the first delete, so no caller can skip it.
 * No event, nobody is told.
 */
final readonly class DeleteListingHandler
{
    public function __construct(
        private ListingRepository $listings,
        private Categories $categories,
        private PhotoFiles $files,
    ) {
    }

    /**
     * @throws ListingNotFound             (incl. a malformed id, and one deleted a moment ago)
     * @throws ListingDeletionNotConfirmed nothing was deleted
     */
    public function __invoke(DeleteListing $command): void
    {
        $photos = $this->categories->holdSteady(function () use ($command): Photos {
            // Locked: a photo added after an unlocked read would leave its files behind.
            $listing = $this->listings->getLocked(self::listingId($command->listingId));

            // Blank is refused on its own: L-3 allows a title of no-break spaces, which `spaced()` makes empty too.
            // A stored title is never null here (L-3), so an unreadable confirmation never matches.
            if ('' === trim($command->confirmation) || self::spaced($command->confirmation) !== self::spaced($listing->title()->toString())) {
                throw ListingDeletionNotConfirmed::create();
            }

            $this->listings->remove($listing);

            return $listing->photos();
        });

        // After the commit, never inside the closure; the reasons are in `RemoveListingPhotoHandler`.
        $this->files->discard(...$photos->toList());
    }

    /** A browser shows a run of spaces as one, so a title copied from the page has lost them. Null: invalid UTF-8. */
    private static function spaced(string $title): ?string
    {
        $spaced = preg_replace('/\s+/u', ' ', $title);

        return null === $spaced ? null : trim($spaced);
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

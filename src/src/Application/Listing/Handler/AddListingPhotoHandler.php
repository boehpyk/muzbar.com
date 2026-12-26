<?php

declare(strict_types=1);

namespace App\Application\Listing\Handler;

use App\Application\Listing\Command\AddListingPhoto;
use App\Domain\Listing\Exception\InvalidListingId;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\Port\PhotoFiles;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\SellerId;

/**
 * Adds a photo in the last place, in every status (L-40). Order: the ids → the files → the locked
 * listing → the row. Not idempotent: a double-submit adds the picture twice, and the seller removes one.
 */
final readonly class AddListingPhotoHandler
{
    public function __construct(
        private ListingRepository $listings,
        private Categories $categories,
        private PhotoFiles $files,
    ) {
    }

    /**
     * @throws ListingNotFound                               (incl. a malformed id, and one deleted while the picture was processed)
     * @throws \App\Domain\Listing\Exception\InvalidSellerId
     * @throws \App\Domain\Listing\Exception\InvalidPhoto    a refused file
     * @throws \App\Domain\Listing\Exception\NotTheSeller    (L-6)
     * @throws \App\Domain\Listing\Exception\TooManyPhotos   (L-39)
     */
    public function __invoke(AddListingPhoto $command): void
    {
        $listingId = self::listingId($command->listingId);
        $sellerId = SellerId::fromString($command->sellerId);

        // THE FILES, THEN THE ROW (M-4, ADR-0046 decision 7): a crash in between leaves two files no row
        // names, which the sweep deletes. And outside `holdSteady()`: decoding takes over a second, and
        // no lock or transaction may wait for it.
        $photo = $this->files->keep($command->uploadedFile);

        try {
            $this->categories->holdSteady(function () use ($listingId, $sellerId, $photo): void {
                // Locked, so of two parallel uploads the second waits and then counts the first's photo.
                $listing = $this->listings->getLocked($listingId);
                $listing->addPhoto($sellerId, $photo);
                $this->listings->savePhotos($listing);
            });
        } catch (\DomainException $e) {
            // A refusal (the listing filled up or was deleted meanwhile) proves that nothing was
            // committed, so the new files can go now. Any other failure proves nothing: the commit may
            // have succeeded, and its row would name the files. Those are left to the sweep.
            // `SetHeaderImageHandler` has no such catch, because nothing can refuse there after `keep()`.
            $this->files->discard($photo);

            throw $e;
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

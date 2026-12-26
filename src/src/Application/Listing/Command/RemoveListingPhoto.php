<?php

declare(strict_types=1);

namespace App\Application\Listing\Command;

/** The seller's intent "remove this photo from my listing". A moderator's is `RemoveListingPhotoAsModerator`. */
final readonly class RemoveListingPhoto
{
    public function __construct(
        public string $listingId,
        public string $sellerId,
        public string $key,
    ) {
    }
}

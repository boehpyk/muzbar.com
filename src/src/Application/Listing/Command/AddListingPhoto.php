<?php

declare(strict_types=1);

namespace App\Application\Listing\Command;

/**
 * The intent "add this picture to my listing". `$sellerId` is who is asking (from the authenticated
 * user), checked against the listing's seller (L-6).
 */
final readonly class AddListingPhoto
{
    /**
     * @param string $uploadedFile path of a local temporary file
     */
    public function __construct(
        public string $listingId,
        public string $sellerId,
        public string $uploadedFile,
    ) {
    }
}

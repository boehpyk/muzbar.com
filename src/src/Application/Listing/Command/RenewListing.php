<?php

declare(strict_types=1);

namespace App\Application\Listing\Command;

/**
 * The intent "keep this listing live for another 30 days" (L-31). `$sellerId` is who is asking (from
 * the authenticated user), checked against the listing's seller (L-6).
 */
final readonly class RenewListing
{
    public function __construct(
        public string $listingId,
        public string $sellerId,
    ) {
    }
}

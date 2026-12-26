<?php

declare(strict_types=1);

namespace App\Application\Listing\Command;

/** The seller's intent "show this photo first". */
final readonly class MakeListingPhotoCover
{
    public function __construct(
        public string $listingId,
        public string $sellerId,
        public string $key,
    ) {
    }
}

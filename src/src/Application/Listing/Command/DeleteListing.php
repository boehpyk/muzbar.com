<?php

declare(strict_types=1);

namespace App\Application\Listing\Command;

/**
 * An admin deletes a listing for good, whatever its status. `$confirmation` is its title as typed:
 * this cannot be undone. Hiding one is `TakeDownListing`.
 */
final readonly class DeleteListing
{
    public function __construct(
        public string $listingId,
        public string $confirmation,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Application\Listing\Command;

/**
 * A moderator's intent "this photo must not be on the site" (L-41). No user id: the role is checked at
 * the door (ADR-0042 D1).
 */
final readonly class RemoveListingPhotoAsModerator
{
    public function __construct(
        public string $listingId,
        public string $key,
    ) {
    }
}

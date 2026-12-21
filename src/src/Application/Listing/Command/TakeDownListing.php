<?php

declare(strict_types=1);

namespace App\Application\Listing\Command;

/**
 * A moderator's intent "take this listing down" (ADR-0042). No user id: the role is
 * checked at the door, and the act has no owner rule to decide (D1, D4).
 */
final readonly class TakeDownListing
{
    public function __construct(
        public string $listingId,
    ) {
    }
}

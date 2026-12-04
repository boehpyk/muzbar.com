<?php

declare(strict_types=1);

namespace App\Application\Notification\Command;

/**
 * "A listing became public: tell the members whose alerts it matches" (ADR-0034 d.1). Also the
 * Messenger message, routed to `async`: two scalars, so it serializes safely. **Renaming this class
 * strands every message already queued** (PHP serializer).
 *
 * `$sellerId` travels with it from `ListingPublished` because Search never selects `seller_id`
 * (S-9), and N-10 needs it.
 */
final readonly class MatchSearchAlerts
{
    public function __construct(
        public string $listingId,
        public string $sellerId,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Notification\Port;

use App\Domain\Notification\Entity\SearchAlert;
use App\Domain\Notification\ValueObject\MatchedListing;

/**
 * A port that **delivers**, not one that returns data (ADR-0030 D4, ADR-0034 d.7): Notification never
 * holds an address. The adapter lives with the address's owner (Identity) and is the only place it
 * exists.
 */
interface Subscribers
{
    /**
     * Tells the alert's subscriber, by email, that `$listing` matched the alert — with a link to the
     * listing, to the alert's search, to their alerts, and to unsubscribe from this alert.
     *
     * @throws \RuntimeException for a missing account (ids only in the message); a mailer failure
     *                           propagates
     */
    public function tell(SearchAlert $alert, MatchedListing $listing): void;
}

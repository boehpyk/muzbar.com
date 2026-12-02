<?php

declare(strict_types=1);

namespace App\Domain\Listing\Port;

use App\Domain\Listing\Entity\Listing;

/**
 * muzbar reminding a seller, by email, that a listing is about to stop being public (L-32, ADR-0032).
 * A port that **delivers**, not one that returns an address (ADR-0030 D4's shape): the adapter lives
 * with the address's owner (Identity) and holds it for one call.
 *
 * Call only after `ListingRepository::saveRenewalReminder()` returned true, inside the same
 * `Categories::holdSteady()` (plan D6).
 */
interface RenewalReminders
{
    /** Tells the listing's seller it stops being public at its `expiresAt`, and how to renew it. */
    public function send(Listing $listing): void;
}

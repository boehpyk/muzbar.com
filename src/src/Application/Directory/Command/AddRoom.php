<?php

declare(strict_types=1);

namespace App\Application\Directory\Command;

/**
 * The intent "this place has a room". `$ownerId` is who is asking (from the session), checked
 * against the place's owner (D-2). Every field arrives as the raw string typed — the value objects
 * are the only parsers; a blank size, capacity or amount means "not given". No defaults.
 */
final readonly class AddRoom
{
    public function __construct(
        public string $serviceProviderId,
        public string $ownerId,
        public string $name,
        public string $area,
        public string $capacity,
        public string $rateAmount,
        public string $rateCurrency,
        public string $equipment,
    ) {
    }
}

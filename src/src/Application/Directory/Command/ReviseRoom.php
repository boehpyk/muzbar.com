<?php

declare(strict_types=1);

namespace App\Application\Directory\Command;

/**
 * The intent "this room is now so". `$roomId` comes from the route only (never the body). A revise
 * replaces every field at once, so a blank size, capacity or amount clears it. No defaults.
 */
final readonly class ReviseRoom
{
    public function __construct(
        public string $serviceProviderId,
        public string $roomId,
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

<?php

declare(strict_types=1);

namespace App\Application\Directory\Command;

/**
 * The intent "this room is gone". `$ownerId` is who is asking (from the session), checked against
 * the place's owner (D-2). Removing a room that is already gone is a no-op (D-18).
 */
final readonly class RemoveRoom
{
    public function __construct(
        public string $serviceProviderId,
        public string $roomId,
        public string $ownerId,
    ) {
    }
}

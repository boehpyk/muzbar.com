<?php

declare(strict_types=1);

namespace App\Application\Directory\Command;

/**
 * A moderator's intent "this photo must not be on the site" (D-28). No user id: the role is checked at
 * the door (ADR-0042 D1).
 */
final readonly class RemovePhotoAsModerator
{
    public function __construct(
        public string $serviceProviderId,
        public string $key,
    ) {
    }
}

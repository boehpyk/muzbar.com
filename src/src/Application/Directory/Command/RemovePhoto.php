<?php

declare(strict_types=1);

namespace App\Application\Directory\Command;

/**
 * The owner's intent "remove this photo from my place" (D-2). Removing one that is already gone is a
 * no-op (D-27). A moderator's is `RemovePhotoAsModerator`.
 */
final readonly class RemovePhoto
{
    public function __construct(
        public string $serviceProviderId,
        public string $ownerId,
        public string $key,
    ) {
    }
}

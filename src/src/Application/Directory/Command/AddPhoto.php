<?php

declare(strict_types=1);

namespace App\Application\Directory\Command;

/**
 * The intent "add this picture to my place". `$ownerId` is who is asking (from the session), checked
 * against the place's owner (D-2).
 */
final readonly class AddPhoto
{
    /**
     * @param string $uploadedFile path of a local temporary file
     */
    public function __construct(
        public string $serviceProviderId,
        public string $ownerId,
        public string $uploadedFile,
    ) {
    }
}

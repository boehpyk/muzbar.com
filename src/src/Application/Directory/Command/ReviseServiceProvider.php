<?php

declare(strict_types=1);

namespace App\Application\Directory\Command;

/**
 * The intent "this is my place now". `$ownerId` is who is asking (from the session), checked against
 * the place's owner (D-2). A revise replaces every field and tick, so a blank channel clears it — no
 * defaults, a caller must say each one. `$publish` is "Save and publish".
 */
final readonly class ReviseServiceProvider
{
    public function __construct(
        public string $serviceProviderId,
        public string $ownerId,
        public string $kind,
        public string $name,
        public string $description,
        public string $address,
        public string $latitude,
        public string $longitude,
        public string $phone,
        public bool $showPhone,
        public string $telegram,
        public bool $showTelegram,
        public string $website,
        public bool $showWebsite,
        public bool $publish,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Application\Directory\Command;

/**
 * The intent "put my place in the directory". `$ownerId` is the signed-in member (D-1 — never from
 * the request body). Field values travel raw, as typed; a blank channel means "none". `$publish` is
 * "Save and publish". No defaults: every value and every tick is the caller's to say.
 */
final readonly class RegisterServiceProvider
{
    public function __construct(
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

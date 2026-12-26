<?php

declare(strict_types=1);

namespace App\Application\Directory\Command;

/** The owner's intent "show this photo first" (D-2). */
final readonly class MakePhotoCover
{
    public function __construct(
        public string $serviceProviderId,
        public string $ownerId,
        public string $key,
    ) {
    }
}

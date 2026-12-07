<?php

declare(strict_types=1);

namespace App\Application\Directory\Command;

/**
 * The intent "take my place down". `$ownerId` is who is asking (from the session), checked against
 * the place's owner (D-2).
 */
final readonly class WithdrawServiceProvider
{
    public function __construct(
        public string $serviceProviderId,
        public string $ownerId,
    ) {
    }
}

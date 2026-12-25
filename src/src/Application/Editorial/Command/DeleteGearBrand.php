<?php

declare(strict_types=1);

namespace App\Application\Editorial\Command;

/** Values travel raw, as typed; {@see \App\Application\Editorial\Handler\DeleteGearBrandHandler}. */
final readonly class DeleteGearBrand
{
    public function __construct(
        public string $brandId,
    ) {
    }
}

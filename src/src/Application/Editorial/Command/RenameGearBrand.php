<?php

declare(strict_types=1);

namespace App\Application\Editorial\Command;

/** Values travel raw, as typed; {@see \App\Application\Editorial\Handler\RenameGearBrandHandler}. */
final readonly class RenameGearBrand
{
    public function __construct(
        public string $brandId,
        public string $name,
    ) {
    }
}

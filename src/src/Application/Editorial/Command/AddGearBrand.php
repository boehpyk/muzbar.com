<?php

declare(strict_types=1);

namespace App\Application\Editorial\Command;

/** Values travel raw, as typed; {@see \App\Application\Editorial\Handler\AddGearBrandHandler}. */
final readonly class AddGearBrand
{
    public function __construct(
        public string $name,
    ) {
    }
}

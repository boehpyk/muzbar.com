<?php

declare(strict_types=1);

namespace App\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\InvalidGearBrandId;
use App\Domain\Shared\ValueObject\UuidIdShape;

/** The identity of a `GearBrand`, minted by its repository. The shape is documented on {@see UuidIdShape}. */
final readonly class GearBrandId
{
    use UuidIdShape;

    private static function malformed(string $value): InvalidGearBrandId
    {
        return InvalidGearBrandId::malformed();
    }
}

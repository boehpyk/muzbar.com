<?php

declare(strict_types=1);

namespace App\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\InvalidGearModelId;
use App\Domain\Shared\ValueObject\UuidIdShape;

/** The identity of a `GearModel`, minted by its repository. The shape is documented on {@see UuidIdShape}. */
final readonly class GearModelId
{
    use UuidIdShape;

    private static function malformed(string $value): InvalidGearModelId
    {
        return InvalidGearModelId::malformed();
    }
}

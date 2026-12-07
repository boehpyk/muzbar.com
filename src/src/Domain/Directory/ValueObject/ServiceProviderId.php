<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidServiceProviderId;
use App\Domain\Shared\ValueObject\UuidIdShape;

/**
 * The identity of a `ServiceProvider` — a place's id, minted by the repository's `nextIdentity()`.
 *
 * The shape (format, no `generate()`, why a trait) is documented once, on {@see UuidIdShape}.
 */
final readonly class ServiceProviderId
{
    use UuidIdShape;

    private static function malformed(string $value): InvalidServiceProviderId
    {
        return InvalidServiceProviderId::malformed();
    }
}

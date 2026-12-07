<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidOwnerId;
use App\Domain\Shared\ValueObject\UuidIdShape;

/**
 * The member who registered a `ServiceProvider` and alone may change it (D-1, D-2) — Directory's
 * local copy of an account id, never Identity's `UserId` (ADR-0019: a context never imports another's
 * value object). Taken from the session only, never from a request body.
 *
 * The shape (format, no `generate()`, why a trait) is documented once, on {@see UuidIdShape}.
 */
final readonly class OwnerId
{
    use UuidIdShape;

    private static function malformed(string $value): InvalidOwnerId
    {
        return InvalidOwnerId::malformed();
    }
}

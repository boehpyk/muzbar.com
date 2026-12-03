<?php

declare(strict_types=1);

namespace App\Domain\Notification\ValueObject;

use App\Domain\Notification\Exception\InvalidSubscriberId;
use App\Domain\Shared\ValueObject\UuidIdShape;

/**
 * The member who holds a `SearchAlert` (N-1) — Notification's local copy of an account id, never
 * Identity's `UserId` (ADR-0019: a context never imports another's value object). Taken from the
 * session only, never from a request body.
 *
 * The shape (format, no `generate()`, why a trait) is documented once, on {@see UuidIdShape}.
 */
final readonly class SubscriberId
{
    use UuidIdShape;

    private static function malformed(string $value): InvalidSubscriberId
    {
        return InvalidSubscriberId::malformed($value);
    }
}

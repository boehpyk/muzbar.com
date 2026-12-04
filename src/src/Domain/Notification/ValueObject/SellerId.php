<?php

declare(strict_types=1);

namespace App\Domain\Notification\ValueObject;

use App\Domain\Notification\Exception\InvalidSellerId;
use App\Domain\Shared\ValueObject\UuidIdShape;

/**
 * The member who published a listing — Notification's local copy, compared with `SubscriberId`
 * **by value** (N-10: two roles, two types, L-22's precedent), never by `equals()`, which refuses
 * a cross-type argument.
 *
 * The shape (format, no `generate()`, why a trait) is documented once, on {@see UuidIdShape}.
 */
final readonly class SellerId
{
    use UuidIdShape;

    private static function malformed(string $value): InvalidSellerId
    {
        return InvalidSellerId::malformed($value);
    }
}

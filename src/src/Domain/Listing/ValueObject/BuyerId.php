<?php

declare(strict_types=1);

namespace App\Domain\Listing\ValueObject;

use App\Domain\Listing\Exception\InvalidBuyerId;
use App\Domain\Shared\ValueObject\UuidIdShape;

/**
 * The member who sent an enquiry: Listing's name for an id another context owns — an `Identity`
 * user id, like {@see SellerId}. One person may be a seller on one listing and a buyer on another;
 * the two roles are two types on purpose, so a `BuyerId` is never passed where a `SellerId` is meant.
 *
 * The shape (format, no `generate()`, why a trait) is documented once, on {@see UuidIdShape}.
 */
final readonly class BuyerId
{
    use UuidIdShape;

    private static function malformed(string $value): InvalidBuyerId
    {
        return InvalidBuyerId::malformed($value);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Notification\ValueObject;

use App\Domain\Notification\Exception\InvalidListingId;
use App\Domain\Shared\ValueObject\UuidIdShape;

/**
 * The published listing an alert is matched against — Notification's local copy of Listing's id
 * (ADR-0019 d.2), never Listing's VO. Taken from `ListingPublished` by the listener, as a string.
 *
 * The shape (format, no `generate()`, why a trait) is documented once, on {@see UuidIdShape}.
 */
final readonly class ListingId
{
    use UuidIdShape;

    private static function malformed(string $value): InvalidListingId
    {
        return InvalidListingId::malformed($value);
    }
}

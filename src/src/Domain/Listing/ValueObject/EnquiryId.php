<?php

declare(strict_types=1);

namespace App\Domain\Listing\ValueObject;

use App\Domain\Listing\Exception\InvalidEnquiryId;
use App\Domain\Shared\ValueObject\UuidIdShape;

/**
 * The identity of an `Enquiry`, minted by `EnquiryRepository::nextIdentity()`.
 *
 * The shape (format, no `generate()`, why a trait) is documented once, on {@see UuidIdShape}.
 */
final readonly class EnquiryId
{
    use UuidIdShape;

    private static function malformed(string $value): InvalidEnquiryId
    {
        return InvalidEnquiryId::malformed($value);
    }
}

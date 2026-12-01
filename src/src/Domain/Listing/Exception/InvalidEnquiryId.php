<?php

declare(strict_types=1);

namespace App\Domain\Listing\Exception;

final class InvalidEnquiryId extends \DomainException
{
    public static function malformed(string $value): self
    {
        return new self(\sprintf('"%s" is not a valid enquiry id.', $value));
    }
}

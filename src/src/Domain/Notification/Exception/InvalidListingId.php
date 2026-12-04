<?php

declare(strict_types=1);

namespace App\Domain\Notification\Exception;

final class InvalidListingId extends \DomainException
{
    public static function malformed(string $value): self
    {
        return new self(\sprintf('"%s" is not a valid listing id.', $value));
    }
}

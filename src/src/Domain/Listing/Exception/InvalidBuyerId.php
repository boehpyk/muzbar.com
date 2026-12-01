<?php

declare(strict_types=1);

namespace App\Domain\Listing\Exception;

final class InvalidBuyerId extends \DomainException
{
    public static function malformed(string $value): self
    {
        return new self(\sprintf('"%s" is not a valid buyer id.', $value));
    }
}

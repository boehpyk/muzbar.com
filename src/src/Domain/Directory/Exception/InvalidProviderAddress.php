<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/** D-5. One fixed message for every refusal, shown as is; the input is never echoed. */
final class InvalidProviderAddress extends \DomainException
{
    public static function create(): self
    {
        return new self('Enter the address on one line, 3–200 characters.');
    }
}

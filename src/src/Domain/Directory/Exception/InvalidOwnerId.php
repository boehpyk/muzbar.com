<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/** A fixed message: the input is never echoed (an exception message reaches logs). */
final class InvalidOwnerId extends \DomainException
{
    public static function malformed(): self
    {
        return new self('Not a valid owner id.');
    }
}

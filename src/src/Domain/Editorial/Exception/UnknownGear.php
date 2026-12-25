<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

/** G-8: a subject is not (or no longer) in the gear list. Fixed message, shown as is. */
final class UnknownGear extends \DomainException
{
    public static function create(?\Throwable $previous = null): self
    {
        return new self('Something here is no longer in the gear list. Check each line.', 0, $previous);
    }
}

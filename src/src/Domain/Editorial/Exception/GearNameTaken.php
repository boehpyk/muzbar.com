<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

use App\Domain\Editorial\ValueObject\GearName;

/**
 * G-3 and G-4: a brand, or a model of the same brand, already has this match key. Thrown by the
 * handlers' pre-check, naming the **stored** spelling, and by the adapter for a race lost at the
 * unique index, which only knows the submitted one.
 */
final class GearNameTaken extends \DomainException
{
    public static function by(GearName $name, ?\Throwable $previous = null): self
    {
        return new self(\sprintf('“%s” is already in the list.', $name->toString()), 0, $previous);
    }
}

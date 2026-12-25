<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

/** G-6. Fixed message, shown as is. */
final class GearNotDeletable extends \DomainException
{
    public static function hasModels(): self
    {
        return new self('Delete this brand\'s models first.');
    }
}

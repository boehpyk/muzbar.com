<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

/** G-6 and G-7. Fixed messages, shown as is. */
final class GearNotDeletable extends \DomainException
{
    public static function hasModels(): self
    {
        return new self('Delete this brand\'s models first.');
    }

    public static function isSubject(): self
    {
        return new self('An article is about this. Edit the article first.');
    }
}

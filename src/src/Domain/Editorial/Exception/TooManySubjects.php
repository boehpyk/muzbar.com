<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

use App\Domain\Editorial\ValueObject\Subjects;

/** G-8. Fixed message, shown as is. */
final class TooManySubjects extends \DomainException
{
    public static function create(): self
    {
        return new self(\sprintf('An article can be about at most %1$d brands and %1$d models.', Subjects::MAX_EACH));
    }
}

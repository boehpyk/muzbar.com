<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

use App\Domain\Directory\ValueObject\Photos;

/**
 * D-26: the place already has `Photos::MAX` photos. Fixed message, shown as is. **Copied, not shared** —
 * its twin is Listing's `TooManyPhotos`.
 */
final class TooManyPhotos extends \DomainException
{
    public const string MESSAGE = 'A place can have at most '.Photos::MAX.' photos. Remove one first.';

    public static function create(): self
    {
        return new self(self::MESSAGE);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Listing\Exception;

use App\Domain\Listing\ValueObject\Photos;

/** L-39: the listing already has `Photos::MAX` photos. Fixed message, shown as is. */
final class TooManyPhotos extends \DomainException
{
    public const string MESSAGE = 'A listing can have at most '.Photos::MAX.' photos. Remove one first.';

    public static function create(): self
    {
        return new self(self::MESSAGE);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Listing\Exception;

/** L-37: a moderator took this listing down, so its seller cannot publish it (ADR-0042). Fixed message, shown as is. */
final class ListingTakenDown extends \DomainException
{
    public const string MESSAGE = 'A moderator took this listing down. It cannot be published.';

    public static function cannotPublish(): self
    {
        return new self(self::MESSAGE);
    }
}

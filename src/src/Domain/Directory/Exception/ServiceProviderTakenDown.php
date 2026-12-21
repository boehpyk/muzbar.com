<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/** D-24: a moderator took this place down, so its owner cannot publish it (ADR-0042). Fixed message, shown as is. */
final class ServiceProviderTakenDown extends \DomainException
{
    public const string MESSAGE = 'A moderator took this place down. It cannot be published.';

    public static function cannotPublish(): self
    {
        return new self(self::MESSAGE);
    }
}

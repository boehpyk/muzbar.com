<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/**
 * Copied, not shared — ADR-0036 D6; the twin is `App\Domain\Listing\Exception\InvalidTelegramHandle`.
 *
 * The message is fixed and shown to the owner as is; it never echoes the input (a username is
 * personal data, and an exception message reaches logs).
 */
final class InvalidTelegramHandle extends \DomainException
{
    public static function create(): self
    {
        return new self('Enter a Telegram username: 5–32 letters, digits or underscores, starting with a letter — e.g. @bassmax.');
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/**
 * Copied, not shared — ADR-0036 D6; the twin is `App\Domain\Listing\Exception\InvalidPhoneNumber`.
 *
 * The message is fixed and shown to the owner as is; it never echoes the input (a phone number is
 * personal data, and an exception message reaches logs).
 */
final class InvalidPhoneNumber extends \DomainException
{
    public static function create(): self
    {
        return new self('Enter the number with its country code, using digits, spaces or hyphens — e.g. +46 70 123 45 67.');
    }
}

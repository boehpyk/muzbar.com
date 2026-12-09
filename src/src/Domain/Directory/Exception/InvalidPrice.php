<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/**
 * A room's hourly rate. Copied from Listing's `InvalidPrice`, not shared — ADR-0037 D6 — and the one
 * place the copy diverges on purpose: these messages are fixed and never echo the input (Listing's
 * do), shown to the owner as they are.
 */
class InvalidPrice extends \DomainException
{
    public static function malformed(): self
    {
        return new self('Enter the hourly rate as a number, e.g. 250 or 250.50.');
    }

    public static function outOfRange(): self
    {
        return new self('Enter an hourly rate between 0.01 and 9,999,999.99.');
    }

    public static function unsupportedCurrency(): UnsupportedCurrency
    {
        return new UnsupportedCurrency('Choose USD, EUR or SEK.');
    }
}

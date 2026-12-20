<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

/**
 * E-3. One message for every cause (the failure contract shows the rule); the named constructors
 * say which rule refused. The input is never echoed.
 */
final class InvalidArticleLede extends \DomainException
{
    private const string MESSAGE = 'Enter a lede of 1–300 characters, as one paragraph without line breaks.';

    public static function blank(): self
    {
        return new self(self::MESSAGE);
    }

    public static function tooLong(): self
    {
        return new self(self::MESSAGE);
    }

    public static function containsControlCharacters(): self
    {
        return new self(self::MESSAGE);
    }
}

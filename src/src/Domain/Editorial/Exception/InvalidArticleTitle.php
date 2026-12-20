<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

/**
 * E-2. One message for every cause (the failure contract shows the admin the rule, not the
 * diagnosis); the named constructors say which rule refused. The input is never echoed.
 */
final class InvalidArticleTitle extends \DomainException
{
    private const string MESSAGE = 'Enter a title of 1–150 characters, on one line.';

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

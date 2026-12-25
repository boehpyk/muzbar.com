<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

/**
 * E-16. Fixed messages, shown to the admin as they are: a blank field gets a request, every other
 * cause the rule. The input is never echoed.
 */
final class InvalidAltText extends \DomainException
{
    private const string RULE = 'Describe the picture in 1–200 characters, on one line.';

    public static function blank(): self
    {
        return new self('Describe the picture.');
    }

    public static function tooLong(): self
    {
        return new self(self::RULE);
    }

    public static function containsControlCharacters(): self
    {
        return new self(self::RULE);
    }
}

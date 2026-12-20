<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

/**
 * E-5. One message for both causes (the failure contract shows the rule); the named constructors
 * say which rule refused. The input is never echoed — unlike `InvalidCategorySlug`, its twin.
 */
final class InvalidArticleSlug extends \DomainException
{
    private const string MESSAGE = 'Use lower-case letters, digits and single hyphens (max 100).';

    public static function malformed(): self
    {
        return new self(self::MESSAGE);
    }

    public static function tooLong(): self
    {
        return new self(self::MESSAGE);
    }
}

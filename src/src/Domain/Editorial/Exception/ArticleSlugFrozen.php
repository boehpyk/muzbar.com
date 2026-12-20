<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

/**
 * E-10: the slug of an article that was ever published is its public URL and never changes. The
 * edit form disables the field, so only a tampered POST or a direct handler call reaches this.
 * Fixed message, shown as is.
 */
final class ArticleSlugFrozen extends \DomainException
{
    /** Also the edit form's help text for the disabled field (`ArticleFormType::SLUG_FROZEN`). */
    public const string MESSAGE = 'The address is fixed once an article has been published.';

    public static function create(): self
    {
        return new self(self::MESSAGE);
    }
}

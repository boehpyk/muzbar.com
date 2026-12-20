<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

/** E-11: only a draft may be deleted. Fixed message, shown as is. */
final class ArticleNotDeletable extends \DomainException
{
    public static function create(): self
    {
        return new self('Only drafts can be deleted. Unpublish it instead.');
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

/** E-8: only a published article can be unpublished — a draft was never public. Fixed message, shown as is. */
final class ArticleNotPublished extends \DomainException
{
    public static function cannotUnpublish(): self
    {
        return new self('This article is not published.');
    }
}

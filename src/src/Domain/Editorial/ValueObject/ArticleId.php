<?php

declare(strict_types=1);

namespace App\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\InvalidArticleId;
use App\Domain\Shared\ValueObject\UuidIdShape;

/**
 * The identity of an `Article`, minted by the repository's `nextIdentity()`.
 *
 * The shape (format, no `generate()`, why a trait) is documented once, on {@see UuidIdShape}.
 */
final readonly class ArticleId
{
    use UuidIdShape;

    private static function malformed(string $value): InvalidArticleId
    {
        return InvalidArticleId::malformed();
    }
}

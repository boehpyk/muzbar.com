<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Persistence\Doctrine\Type;

use App\Domain\Editorial\Exception\InvalidArticleSlug;
use App\Domain\Editorial\ValueObject\ArticleSlug;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\StringType;

/**
 * Maps `ArticleSlug` onto a `VARCHAR(100)` column. The width lives in the mapping, the rule (E-5) in the VO (ADR-0041, the `ProviderNameType` shape).
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 */
final class ArticleSlugType extends StringType
{
    public const string NAME = 'editorial_article_slug';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?ArticleSlug
    {
        if (null === $value || $value instanceof ArticleSlug) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ArticleSlug::class]);
        }

        try {
            return ArticleSlug::fromString($value);
        } catch (InvalidArticleSlug $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof ArticleSlug) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ArticleSlug::class]);
        }

        try {
            return ArticleSlug::fromString($value)->toString();
        } catch (InvalidArticleSlug $e) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ArticleSlug::class], $e);
        }
    }
}

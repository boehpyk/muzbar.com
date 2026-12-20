<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Persistence\Doctrine\Type;

use App\Domain\Editorial\Exception\InvalidArticleTitle;
use App\Domain\Editorial\ValueObject\ArticleTitle;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\StringType;

/**
 * Maps `ArticleTitle` onto a `VARCHAR(150)` column. The width lives in the mapping, the rule (E-2) in the VO (ADR-0041, the `ProviderNameType` shape).
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 */
final class ArticleTitleType extends StringType
{
    public const string NAME = 'editorial_article_title';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?ArticleTitle
    {
        if (null === $value || $value instanceof ArticleTitle) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ArticleTitle::class]);
        }

        try {
            return ArticleTitle::fromString($value);
        } catch (InvalidArticleTitle $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof ArticleTitle) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ArticleTitle::class]);
        }

        try {
            return ArticleTitle::fromString($value)->toString();
        } catch (InvalidArticleTitle $e) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ArticleTitle::class], $e);
        }
    }
}

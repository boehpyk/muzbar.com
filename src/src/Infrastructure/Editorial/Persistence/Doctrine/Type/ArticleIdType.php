<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Persistence\Doctrine\Type;

use App\Domain\Editorial\Exception\InvalidArticleId;
use App\Domain\Editorial\ValueObject\ArticleId;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\GuidType;

/**
 * Maps `ArticleId` onto a Postgres `UUID` column (ADR-0041, the `ServiceProviderIdType` shape).
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 */
final class ArticleIdType extends GuidType
{
    public const string NAME = 'editorial_article_id';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?ArticleId
    {
        if (null === $value || $value instanceof ArticleId) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ArticleId::class]);
        }

        try {
            return ArticleId::fromString($value);
        } catch (InvalidArticleId $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof ArticleId) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ArticleId::class]);
        }

        try {
            return ArticleId::fromString($value)->toString();
        } catch (InvalidArticleId $e) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ArticleId::class], $e);
        }
    }
}

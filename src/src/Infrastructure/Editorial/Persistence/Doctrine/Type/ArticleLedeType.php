<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Persistence\Doctrine\Type;

use App\Domain\Editorial\Exception\InvalidArticleLede;
use App\Domain\Editorial\ValueObject\ArticleLede;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\StringType;

/**
 * Maps `ArticleLede` onto a `VARCHAR(300)` column. The width lives in the mapping, the rule (E-3) in the VO (ADR-0041, the `ProviderNameType` shape).
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 */
final class ArticleLedeType extends StringType
{
    public const string NAME = 'editorial_article_lede';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?ArticleLede
    {
        if (null === $value || $value instanceof ArticleLede) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ArticleLede::class]);
        }

        try {
            return ArticleLede::fromString($value);
        } catch (InvalidArticleLede $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof ArticleLede) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ArticleLede::class]);
        }

        try {
            return ArticleLede::fromString($value)->toString();
        } catch (InvalidArticleLede $e) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ArticleLede::class], $e);
        }
    }
}

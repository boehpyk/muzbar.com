<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Persistence\Doctrine\Type;

use App\Domain\Editorial\Exception\InvalidArticleText;
use App\Domain\Editorial\ValueObject\ArticleText;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\TextType;

/**
 * Maps `ArticleText` onto a `TEXT` column — no length cap (E-4); the rule lives in the VO (ADR-0041, the `ProviderDescriptionType` shape).
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 */
final class ArticleTextType extends TextType
{
    public const string NAME = 'editorial_article_text';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?ArticleText
    {
        if (null === $value || $value instanceof ArticleText) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ArticleText::class]);
        }

        try {
            return ArticleText::fromString($value);
        } catch (InvalidArticleText $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof ArticleText) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ArticleText::class]);
        }

        try {
            return ArticleText::fromString($value)->toString();
        } catch (InvalidArticleText $e) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ArticleText::class], $e);
        }
    }
}

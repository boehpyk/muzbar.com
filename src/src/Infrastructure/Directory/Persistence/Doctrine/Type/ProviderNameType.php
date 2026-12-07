<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Persistence\Doctrine\Type;

use App\Domain\Directory\Exception\InvalidProviderName;
use App\Domain\Directory\ValueObject\ProviderName;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\StringType;

/**
 * Maps `ProviderName` onto a `VARCHAR(100)` column. The width lives in the mapping, the rule (D-3) in the VO.
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 */
final class ProviderNameType extends StringType
{
    public const string NAME = 'directory_provider_name';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?ProviderName
    {
        if (null === $value || $value instanceof ProviderName) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ProviderName::class]);
        }

        try {
            return ProviderName::fromString($value);
        } catch (InvalidProviderName $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof ProviderName) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ProviderName::class]);
        }

        try {
            return ProviderName::fromString($value)->toString();
        } catch (InvalidProviderName $e) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ProviderName::class], $e);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Persistence\Doctrine\Type;

use App\Domain\Directory\Exception\InvalidProviderDescription;
use App\Domain\Directory\ValueObject\ProviderDescription;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\StringType;

/**
 * Maps `ProviderDescription` onto a `VARCHAR(5000)` column. The width lives in the mapping, the rule (D-4) in the VO.
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 */
final class ProviderDescriptionType extends StringType
{
    public const string NAME = 'directory_provider_description';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?ProviderDescription
    {
        if (null === $value || $value instanceof ProviderDescription) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ProviderDescription::class]);
        }

        try {
            return ProviderDescription::fromString($value);
        } catch (InvalidProviderDescription $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof ProviderDescription) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ProviderDescription::class]);
        }

        try {
            return ProviderDescription::fromString($value)->toString();
        } catch (InvalidProviderDescription $e) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ProviderDescription::class], $e);
        }
    }
}

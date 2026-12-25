<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Persistence\Doctrine\Type;

use App\Domain\Editorial\Exception\InvalidGearName;
use App\Domain\Editorial\ValueObject\GearName;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\StringType;

/**
 * Maps `GearName` onto a `VARCHAR(100)` column. The width lives in the mapping, the rule (G-1) in the VO (ADR-0041, the `ProviderNameType` shape).
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 */
final class GearNameType extends StringType
{
    public const string NAME = 'editorial_gear_name';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?GearName
    {
        if (null === $value || $value instanceof GearName) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', GearName::class]);
        }

        try {
            return GearName::fromString($value);
        } catch (InvalidGearName $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof GearName) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', GearName::class]);
        }

        try {
            return GearName::fromString($value)->toString();
        } catch (InvalidGearName $e) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', GearName::class], $e);
        }
    }
}

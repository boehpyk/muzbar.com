<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Persistence\Doctrine\Type;

use App\Domain\Editorial\Exception\InvalidGearBrandId;
use App\Domain\Editorial\ValueObject\GearBrandId;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\GuidType;

/**
 * Maps `GearBrandId` onto a Postgres `UUID` column (ADR-0041, the `ServiceProviderIdType` shape).
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 */
final class GearBrandIdType extends GuidType
{
    public const string NAME = 'editorial_gear_brand_id';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?GearBrandId
    {
        if (null === $value || $value instanceof GearBrandId) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', GearBrandId::class]);
        }

        try {
            return GearBrandId::fromString($value);
        } catch (InvalidGearBrandId $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof GearBrandId) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', GearBrandId::class]);
        }

        try {
            return GearBrandId::fromString($value)->toString();
        } catch (InvalidGearBrandId $e) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', GearBrandId::class], $e);
        }
    }
}

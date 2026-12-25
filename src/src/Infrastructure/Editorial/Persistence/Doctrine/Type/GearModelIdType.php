<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Persistence\Doctrine\Type;

use App\Domain\Editorial\Exception\InvalidGearModelId;
use App\Domain\Editorial\ValueObject\GearModelId;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\GuidType;

/**
 * Maps `GearModelId` onto a Postgres `UUID` column (ADR-0041, the `ServiceProviderIdType` shape).
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 */
final class GearModelIdType extends GuidType
{
    public const string NAME = 'editorial_gear_model_id';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?GearModelId
    {
        if (null === $value || $value instanceof GearModelId) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', GearModelId::class]);
        }

        try {
            return GearModelId::fromString($value);
        } catch (InvalidGearModelId $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof GearModelId) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', GearModelId::class]);
        }

        try {
            return GearModelId::fromString($value)->toString();
        } catch (InvalidGearModelId $e) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', GearModelId::class], $e);
        }
    }
}

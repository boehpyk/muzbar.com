<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Persistence\Doctrine\Type;

use App\Domain\Directory\Exception\InvalidOwnerId;
use App\Domain\Directory\ValueObject\OwnerId;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\GuidType;

/**
 * Maps `OwnerId` (Directory's name for an Identity user id) onto a `UUID` column. No FK (ADR-0009 d.4).
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 */
final class OwnerIdType extends GuidType
{
    public const string NAME = 'directory_owner_id';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?OwnerId
    {
        if (null === $value || $value instanceof OwnerId) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', OwnerId::class]);
        }

        try {
            return OwnerId::fromString($value);
        } catch (InvalidOwnerId $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof OwnerId) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', OwnerId::class]);
        }

        try {
            return OwnerId::fromString($value)->toString();
        } catch (InvalidOwnerId $e) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', OwnerId::class], $e);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Persistence\Doctrine\Type;

use App\Domain\Directory\Exception\InvalidServiceProviderId;
use App\Domain\Directory\ValueObject\ServiceProviderId;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\GuidType;

/**
 * Maps `ServiceProviderId` onto a Postgres `UUID` column (the `CategoryIdType` shape).
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 */
final class ServiceProviderIdType extends GuidType
{
    public const string NAME = 'directory_service_provider_id';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?ServiceProviderId
    {
        if (null === $value || $value instanceof ServiceProviderId) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ServiceProviderId::class]);
        }

        try {
            return ServiceProviderId::fromString($value);
        } catch (InvalidServiceProviderId $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof ServiceProviderId) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ServiceProviderId::class]);
        }

        try {
            return ServiceProviderId::fromString($value)->toString();
        } catch (InvalidServiceProviderId $e) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ServiceProviderId::class], $e);
        }
    }
}

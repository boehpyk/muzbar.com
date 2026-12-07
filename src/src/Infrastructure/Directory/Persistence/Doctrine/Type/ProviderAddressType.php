<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Persistence\Doctrine\Type;

use App\Domain\Directory\Exception\InvalidProviderAddress;
use App\Domain\Directory\ValueObject\ProviderAddress;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\StringType;

/**
 * Maps `ProviderAddress` onto a `VARCHAR(200)` column. The width lives in the mapping, the rule (D-5) in the VO.
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 */
final class ProviderAddressType extends StringType
{
    public const string NAME = 'directory_provider_address';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?ProviderAddress
    {
        if (null === $value || $value instanceof ProviderAddress) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ProviderAddress::class]);
        }

        try {
            return ProviderAddress::fromString($value);
        } catch (InvalidProviderAddress $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof ProviderAddress) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ProviderAddress::class]);
        }

        try {
            return ProviderAddress::fromString($value)->toString();
        } catch (InvalidProviderAddress $e) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', ProviderAddress::class], $e);
        }
    }
}

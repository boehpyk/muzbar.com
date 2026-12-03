<?php

declare(strict_types=1);

namespace App\Infrastructure\Notification\Persistence\Doctrine\Type;

use App\Domain\Notification\Exception\InvalidSearchAlertId;
use App\Domain\Notification\ValueObject\SearchAlertId;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\GuidType;

/**
 * Maps `SearchAlertId` (minted by `SearchAlertRepository::nextIdentity()`) onto a `UUID` column.
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 */
final class SearchAlertIdType extends GuidType
{
    public const string NAME = 'notification_search_alert_id';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?SearchAlertId
    {
        if (null === $value || $value instanceof SearchAlertId) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', SearchAlertId::class]);
        }

        try {
            return SearchAlertId::fromString($value);
        } catch (InvalidSearchAlertId $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof SearchAlertId) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', SearchAlertId::class]);
        }

        try {
            return SearchAlertId::fromString($value)->toString();
        } catch (InvalidSearchAlertId $e) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', SearchAlertId::class], $e);
        }
    }
}

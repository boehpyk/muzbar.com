<?php

declare(strict_types=1);

namespace App\Infrastructure\Notification\Persistence\Doctrine\Type;

use App\Domain\Notification\Exception\InvalidSubscriberId;
use App\Domain\Notification\ValueObject\SubscriberId;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\GuidType;

/**
 * Maps `SubscriberId` (Notification's name for the Identity user who owns an alert, ADR-0019 d.1)
 * onto a `UUID` column. No FK (ADR-0009 d.4).
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 */
final class SubscriberIdType extends GuidType
{
    public const string NAME = 'notification_subscriber_id';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?SubscriberId
    {
        if (null === $value || $value instanceof SubscriberId) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', SubscriberId::class]);
        }

        try {
            return SubscriberId::fromString($value);
        } catch (InvalidSubscriberId $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof SubscriberId) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', SubscriberId::class]);
        }

        try {
            return SubscriberId::fromString($value)->toString();
        } catch (InvalidSubscriberId $e) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', SubscriberId::class], $e);
        }
    }
}

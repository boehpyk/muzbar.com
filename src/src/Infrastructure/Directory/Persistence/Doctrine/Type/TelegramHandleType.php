<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Persistence\Doctrine\Type;

use App\Domain\Directory\Exception\InvalidTelegramHandle;
use App\Domain\Directory\ValueObject\TelegramHandle;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\StringType;

/**
 * Maps `TelegramHandle` onto a nullable `VARCHAR(32)` column of `directory_service_provider` (ADR-0036 D6). The width
 * lives in the mapping, the rule in the VO. A stored value is the canonical form, which `fromInput()`
 * re-parses unchanged.
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 *
 * Neither exception echoes the value: a handle is personal data, and these messages reach logs.
 */
final class TelegramHandleType extends StringType
{
    public const string NAME = 'directory_telegram_handle';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?TelegramHandle
    {
        if (null === $value || $value instanceof TelegramHandle) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', TelegramHandle::class]);
        }

        try {
            return TelegramHandle::fromInput($value);
        } catch (InvalidTelegramHandle $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof TelegramHandle) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', TelegramHandle::class]);
        }

        try {
            return TelegramHandle::fromInput($value)->toString();
        } catch (InvalidTelegramHandle $e) {
            throw InvalidType::new('[redacted]', self::NAME, ['null', 'string', TelegramHandle::class], $e);
        }
    }
}

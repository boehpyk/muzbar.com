<?php

declare(strict_types=1);

namespace App\Infrastructure\Notification\Persistence\Doctrine\Type;

use App\Domain\Notification\Exception\InvalidAlertCriteria;
use App\Domain\Notification\ValueObject\AlertCriteria;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\JsonbType;

/**
 * Maps `AlertCriteria` onto a `JSONB` column as exactly `toQuery()` — the browse URL's surviving
 * parameters, every scalar a string (ADR-0033 d.2). Hydration goes back through
 * `AlertCriteria::fromQuery()`, so the POST and the row share **one parser**.
 *
 * WHY A BAD ROW IS FATAL: a stored criteria the parser refuses was written around the aggregate.
 * Dropping the bad part would broaden the alert (the failure ADR-0033 d.3 exists to prevent), so it
 * fails loudly instead. Messages never quote the row: it may hold a member's search text.
 */
final class AlertCriteriaType extends JsonbType
{
    public const string NAME = 'notification_alert_criteria';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?AlertCriteria
    {
        $decoded = parent::convertToPHPValue($value, $platform);

        if (null === $decoded) {
            return null;
        }

        if (!\is_array($decoded)) {
            throw ValueNotConvertible::new('(criteria)', self::NAME, 'expected a JSON object.');
        }

        $category = $decoded['category'] ?? null;
        $q = $decoded['q'] ?? null;
        $f = $decoded['f'] ?? [];
        $r = $decoded['r'] ?? [];
        $price = $decoded['price'] ?? [];
        $near = $decoded['near'] ?? []; // absent on every row stored before search-near

        if ((null !== $category && !\is_string($category)) || (null !== $q && !\is_string($q)) || !\is_array($f) || !\is_array($r) || !\is_array($price) || !\is_array($near)) {
            throw ValueNotConvertible::new('(criteria)', self::NAME, 'unexpected shape.');
        }

        try {
            return AlertCriteria::fromQuery($category, $f, $r, $price, $q, $near);
        } catch (InvalidAlertCriteria $e) {
            throw ValueNotConvertible::new('(criteria)', self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!$value instanceof AlertCriteria) {
            throw InvalidType::new($value, self::NAME, ['null', AlertCriteria::class]);
        }

        return parent::convertToDatabaseValue($value->toQuery(), $platform);
    }
}

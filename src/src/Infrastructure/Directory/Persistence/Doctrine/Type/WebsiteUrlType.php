<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Persistence\Doctrine\Type;

use App\Domain\Directory\Exception\InvalidWebsiteUrl;
use App\Domain\Directory\ValueObject\WebsiteUrl;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\StringType;

/**
 * Maps `WebsiteUrl` onto a nullable `VARCHAR(200)` column of `directory_service_provider` (ADR-0036 D7). The width
 * lives in the mapping, the rule in the VO. A stored value is the canonical form, which `fromInput()`
 * re-parses unchanged.
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 *
 * Neither exception echoes the value: a handle is personal data, and these messages reach logs.
 */
final class WebsiteUrlType extends StringType
{
    public const string NAME = 'directory_website_url';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?WebsiteUrl
    {
        if (null === $value || $value instanceof WebsiteUrl) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', WebsiteUrl::class]);
        }

        try {
            return WebsiteUrl::fromInput($value);
        } catch (InvalidWebsiteUrl $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof WebsiteUrl) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', WebsiteUrl::class]);
        }

        try {
            return WebsiteUrl::fromInput($value)->toString();
        } catch (InvalidWebsiteUrl $e) {
            throw InvalidType::new('[redacted]', self::NAME, ['null', 'string', WebsiteUrl::class], $e);
        }
    }
}

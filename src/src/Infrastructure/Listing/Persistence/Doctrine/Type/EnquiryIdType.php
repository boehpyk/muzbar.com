<?php

declare(strict_types=1);

namespace App\Infrastructure\Listing\Persistence\Doctrine\Type;

use App\Domain\Listing\Exception\InvalidEnquiryId;
use App\Domain\Listing\ValueObject\EnquiryId;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\GuidType;

/**
 * Maps `EnquiryId` onto a Postgres `UUID` column (the `ListingIdType` shape).
 *
 * A stored value the VO refuses is a row written around the aggregate and fails loudly on the way
 * up; a string on the way down goes through the VO, so a bound parameter is checked here rather
 * than by PostgreSQL with no PHP context.
 */
final class EnquiryIdType extends GuidType
{
    public const string NAME = 'listing_enquiry_id';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?EnquiryId
    {
        if (null === $value || $value instanceof EnquiryId) {
            return $value;
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', EnquiryId::class]);
        }

        try {
            return EnquiryId::fromString($value);
        } catch (InvalidEnquiryId $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if ($value instanceof EnquiryId) {
            return $value->toString();
        }

        if (!\is_string($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', EnquiryId::class]);
        }

        try {
            return EnquiryId::fromString($value)->toString();
        } catch (InvalidEnquiryId $e) {
            throw InvalidType::new($value, self::NAME, ['null', 'string', EnquiryId::class], $e);
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Persistence\Doctrine\Type;

use App\Domain\Editorial\ValueObject\AltText;
use App\Domain\Editorial\ValueObject\HeaderImage;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\JsonbType;

/**
 * Maps an article's `HeaderImage` onto the nullable `header_image` JSONB column:
 * `{"key","width","height","alt"}`.
 *
 * The one encoder and decoder (`SubjectsType`'s shape): `DbalArticles` decodes through it too. The
 * keys are a storage format — frozen, and `key` is named in SQL by the media sweep's query. A
 * malformed row refuses to hydrate; it is our fault, so never the 422 a Domain refusal becomes.
 */
final class HeaderImageType extends JsonbType
{
    public const string NAME = 'editorial_header_image';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?HeaderImage
    {
        $decoded = parent::convertToPHPValue($value, $platform);

        if (null === $decoded) {
            return null;
        }

        if (!\is_array($decoded)
            || 4 !== \count($decoded)
            || !\is_string($key = $decoded['key'] ?? null)
            || !\is_int($width = $decoded['width'] ?? null)
            || !\is_int($height = $decoded['height'] ?? null)
            || !\is_string($alt = $decoded['alt'] ?? null)
        ) {
            throw ValueNotConvertible::new($value, self::NAME, 'expected {"key": "…", "width": …, "height": …, "alt": "…"}.');
        }

        try {
            return HeaderImage::of($key, $width, $height, AltText::fromString($alt));
        } catch (\DomainException $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!$value instanceof HeaderImage) {
            throw InvalidType::new($value, self::NAME, ['null', HeaderImage::class]);
        }

        return parent::convertToDatabaseValue([
            'key' => $value->key(),
            'width' => $value->width(),
            'height' => $value->height(),
            'alt' => $value->alt()->toString(),
        ], $platform);
    }
}

<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Persistence\Doctrine\Type;

use App\Domain\Directory\ValueObject\Photo;
use App\Domain\Directory\ValueObject\Photos;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\JsonbType;

/**
 * Maps a place's `Photos` onto the `photos` JSONB column: `[{"key","width","height"}, …]`, the cover
 * first.
 *
 * The one encoder and decoder: the read models and the erasure decode through it too. The keys are a
 * storage format — frozen, and `key` is named outside this class by the media sweep's SQL. A malformed
 * row refuses to hydrate; it is our fault, so never the refusal a Domain exception becomes.
 *
 * **Copied, not shared** — its twin is Listing's `ListingPhotosType` (ADR-0036 decision 1).
 */
final class ServiceProviderPhotosType extends JsonbType
{
    public const string NAME = 'directory_photos';

    /** The column is NOT NULL: a null is as malformed as any other value that is not a list. */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): Photos
    {
        $decoded = parent::convertToPHPValue($value, $platform);

        if (!\is_array($decoded) || !array_is_list($decoded)) {
            throw ValueNotConvertible::new($value, self::NAME, 'expected a JSON array of photos.');
        }

        try {
            return Photos::of(...array_map(static fn (mixed $stored): Photo => self::photo($value, $stored), $decoded));
        } catch (\DomainException|\InvalidArgumentException $e) {
            // A bad key or size, more than `MAX`; two photos with one key.
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): string
    {
        if (!$value instanceof Photos) {
            throw InvalidType::new($value, self::NAME, [Photos::class]);
        }

        return parent::convertToDatabaseValue(array_map(static fn (Photo $photo): array => [
            'key' => $photo->key(),
            'width' => $photo->width(),
            'height' => $photo->height(),
        ], $value->toList()), $platform);
    }

    private static function photo(mixed $value, mixed $stored): Photo
    {
        if (!\is_array($stored)
            || 3 !== \count($stored)
            || !\is_string($key = $stored['key'] ?? null)
            || !\is_int($width = $stored['width'] ?? null)
            || !\is_int($height = $stored['height'] ?? null)
        ) {
            throw ValueNotConvertible::new($value, self::NAME, 'expected {"key": "…", "width": …, "height": …} for every photo.');
        }

        return Photo::of($key, $width, $height);
    }
}

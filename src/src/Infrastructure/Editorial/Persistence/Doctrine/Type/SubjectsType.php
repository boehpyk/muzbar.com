<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Persistence\Doctrine\Type;

use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\GearModelId;
use App\Domain\Editorial\ValueObject\Subjects;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\JsonbType;

/**
 * Maps an article's `Subjects` onto the `subjects` JSONB column: `{"brands":[id…],"models":[id…]}`.
 *
 * The one encoder and decoder (`RoomListType`'s shape): `DbalArticles` decodes through it too. The
 * keys are a storage format — frozen, and named in SQL by `DbalGear::articlesAbout()` and
 * `DoctrineArticleRepository`. A malformed row refuses to hydrate.
 */
final class SubjectsType extends JsonbType
{
    public const string NAME = 'editorial_subjects';

    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?Subjects
    {
        $decoded = parent::convertToPHPValue($value, $platform);

        if (null === $decoded) {
            return null;
        }

        if (!\is_array($decoded) || 2 !== \count($decoded)) {
            throw ValueNotConvertible::new($value, self::NAME, 'expected {"brands": […], "models": […]}.');
        }

        try {
            return Subjects::of(
                array_map(GearBrandId::fromString(...), self::ids($value, $decoded['brands'] ?? null)),
                array_map(GearModelId::fromString(...), self::ids($value, $decoded['models'] ?? null)),
            );
        } catch (\DomainException $e) {
            throw ValueNotConvertible::new($value, self::NAME, $e->getMessage(), $e);
        }
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!$value instanceof Subjects) {
            throw InvalidType::new($value, self::NAME, ['null', Subjects::class]);
        }

        return parent::convertToDatabaseValue([
            'brands' => array_map(static fn (GearBrandId $id): string => $id->toString(), $value->brands()),
            'models' => array_map(static fn (GearModelId $id): string => $id->toString(), $value->models()),
        ], $platform);
    }

    /** @return list<string> */
    private static function ids(mixed $value, mixed $ids): array
    {
        if (!\is_array($ids) || !array_is_list($ids)) {
            throw ValueNotConvertible::new($value, self::NAME, 'expected a list of ids.');
        }

        return array_map(
            static fn (mixed $id): string => \is_string($id) ? $id : throw ValueNotConvertible::new($value, self::NAME, 'expected string ids.'),
            $ids,
        );
    }
}

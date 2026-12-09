<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Persistence\Doctrine\Type;

use App\Domain\Directory\Entity\Room;
use App\Domain\Directory\ValueObject\Currency;
use App\Domain\Directory\ValueObject\Price;
use App\Domain\Directory\ValueObject\RoomArea;
use App\Domain\Directory\ValueObject\RoomCapacity;
use App\Domain\Directory\ValueObject\RoomEquipment;
use App\Domain\Directory\ValueObject\RoomId;
use App\Domain\Directory\ValueObject\RoomName;
use Doctrine\DBAL\Platforms\AbstractPlatform;
use Doctrine\DBAL\Types\Exception\InvalidType;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\DBAL\Types\JsonbType;

/**
 * Maps a place's `list<Room>` onto the `rooms` JSONB column (ADR-0037 D3):
 * `[{"id","name","area","capacity","rate":{"amount","currency"}|null,"equipment"}]`, in display order.
 *
 * THE ONE ENCODER AND DECODER. The keys are a storage format: renaming one strands every stored row.
 * `DbalPlaces` decodes its raw column through this type too (`convertToPHPValue(…, self::NAME)`), so
 * the aggregate and the read models cannot read the shape two ways.
 *
 * WHY A BAD ROW IS FATAL (D11, the `OAuthIdentitySetType` precedent): every field goes back through
 * its value object; a currency no longer allowed, a tightened bound or a wrong key set refuses to
 * hydrate instead of silently dropping a room. Messages never quote stored text (it is the owner's).
 */
final class RoomListType extends JsonbType
{
    public const string NAME = 'directory_room_list';

    private const array KEYS = ['area', 'capacity', 'equipment', 'id', 'name', 'rate'];

    /**
     * @return list<Room>|null
     */
    public function convertToPHPValue(mixed $value, AbstractPlatform $platform): ?array
    {
        $decoded = parent::convertToPHPValue($value, $platform);

        if (null === $decoded) {
            return null;
        }

        if (!\is_array($decoded) || !array_is_list($decoded)) {
            throw ValueNotConvertible::new($value, self::NAME, 'expected a JSON array of rooms.');
        }

        $rooms = [];

        foreach ($decoded as $stored) {
            $rooms[] = self::room($value, $stored);
        }

        return $rooms;
    }

    public function convertToDatabaseValue(mixed $value, AbstractPlatform $platform): ?string
    {
        if (null === $value) {
            return null;
        }

        if (!\is_array($value)) {
            throw InvalidType::new($value, self::NAME, ['null', 'list<'.Room::class.'>']);
        }

        $stored = [];

        foreach ($value as $room) {
            if (!$room instanceof Room) {
                throw InvalidType::new($room, self::NAME, ['null', 'list<'.Room::class.'>']);
            }

            $rate = $room->hourlyRate();

            $stored[] = [
                'id' => $room->id()->toString(),
                'name' => $room->name()->toString(),
                'area' => $room->area()?->toInt(),
                'capacity' => $room->capacity()?->toInt(),
                'rate' => null === $rate ? null : [
                    'amount' => $rate->amountInMinorUnits(),
                    'currency' => $rate->currency()->value,
                ],
                'equipment' => $room->equipment()->toString(),
            ];
        }

        return parent::convertToDatabaseValue($stored, $platform);
    }

    private static function room(mixed $value, mixed $stored): Room
    {
        if (!\is_array($stored)) {
            throw ValueNotConvertible::new($value, self::NAME, 'expected a JSON object per room.');
        }

        $keys = array_keys($stored);
        sort($keys);

        if (self::KEYS !== $keys
            || !\is_string($stored['id'])
            || !\is_string($stored['name'])
            || !(null === $stored['area'] || \is_int($stored['area']))
            || !(null === $stored['capacity'] || \is_int($stored['capacity']))
            || !\is_string($stored['equipment'])
            || !(null === $stored['rate'] || self::isRateShape($stored['rate']))
        ) {
            throw ValueNotConvertible::new($value, self::NAME, 'unexpected room shape.');
        }

        try {
            /** @var array{amount: int, currency: string}|null $rate */
            $rate = $stored['rate'];

            return Room::reconstitute(
                RoomId::fromString($stored['id']),
                RoomName::fromString($stored['name']),
                null === $stored['area'] ? null : RoomArea::fromInt($stored['area']),
                null === $stored['capacity'] ? null : RoomCapacity::fromInt($stored['capacity']),
                null === $rate ? null : Price::fromMinorUnits($rate['amount'], Currency::fromCode($rate['currency'])),
                RoomEquipment::fromString($stored['equipment']),
            );
        } catch (\DomainException $e) {
            // The VO's own (fixed) message, never the stored text.
            throw ValueNotConvertible::new($value, self::NAME, 'invalid room: '.$e->getMessage(), $e);
        }
    }

    private static function isRateShape(mixed $rate): bool
    {
        if (!\is_array($rate)) {
            return false;
        }

        $keys = array_keys($rate);
        sort($keys);

        return ['amount', 'currency'] === $keys && \is_int($rate['amount']) && \is_string($rate['currency']);
    }
}

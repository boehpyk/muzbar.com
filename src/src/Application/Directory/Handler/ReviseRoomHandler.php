<?php

declare(strict_types=1);

namespace App\Application\Directory\Handler;

use App\Application\Directory\Command\ReviseRoom;
use App\Domain\Directory\Exception\InvalidRoomId;
use App\Domain\Directory\Exception\InvalidServiceProviderId;
use App\Domain\Directory\Exception\RoomNotFound;
use App\Domain\Directory\Exception\ServiceProviderNotFound;
use App\Domain\Directory\Port\ServiceProviderRepository;
use App\Domain\Directory\ValueObject\Currency;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\Price;
use App\Domain\Directory\ValueObject\RoomArea;
use App\Domain\Directory\ValueObject\RoomCapacity;
use App\Domain\Directory\ValueObject\RoomEquipment;
use App\Domain\Directory\ValueObject\RoomId;
use App\Domain\Directory\ValueObject\RoomName;
use App\Domain\Directory\ValueObject\ServiceProviderId;

/**
 * Revises one room of a place — every field at once, so a blank size, capacity or amount clears it.
 * Refusals in {@see AddRoomHandler}'s form order, then the aggregate's D-2 → `RoomNotFound` → D-16.
 */
final readonly class ReviseRoomHandler
{
    public function __construct(
        private ServiceProviderRepository $providers,
    ) {
    }

    /**
     * The save may also throw Doctrine's optimistic-lock exception when another save overtook this
     * load (D-13) — the controller's to map to a 409; the Application layer does not name it.
     *
     * @throws ServiceProviderNotFound                              (incl. a malformed id)
     * @throws RoomNotFound                                         (incl. a malformed room id)
     * @throws \App\Domain\Directory\Exception\InvalidOwnerId
     * @throws \App\Domain\Directory\Exception\InvalidRoomName
     * @throws \App\Domain\Directory\Exception\InvalidRoomArea
     * @throws \App\Domain\Directory\Exception\InvalidRoomCapacity
     * @throws \App\Domain\Directory\Exception\InvalidPrice         (currency, then amount)
     * @throws \App\Domain\Directory\Exception\InvalidRoomEquipment
     * @throws \App\Domain\Directory\Exception\NotTheOwner          D-2
     * @throws \App\Domain\Directory\Exception\RoomNameTaken        D-16
     */
    public function __invoke(ReviseRoom $command): void
    {
        $provider = $this->providers->find(self::serviceProviderId($command->serviceProviderId))
            ?? throw ServiceProviderNotFound::create();
        $roomId = self::roomId($command->roomId);
        $owner = OwnerId::fromString($command->ownerId);
        $name = RoomName::fromString($command->name);
        // Blank (after ASCII spaces only — `trim()`'s default list would eat "\0") clears the field.
        $area = '' === trim($command->area, ' ') ? null : RoomArea::fromInput($command->area);
        $capacity = '' === trim($command->capacity, ' ') ? null : RoomCapacity::fromInput($command->capacity);
        // A blank amount is "no rate" whatever the currency says — the currency is not even read.
        $rate = '' === trim($command->rateAmount, ' ')
            ? null
            : Price::fromDecimal($command->rateAmount, Currency::fromCode($command->rateCurrency));
        $equipment = RoomEquipment::fromString($command->equipment);

        $provider->reviseRoom($owner, $roomId, $name, $area, $capacity, $rate, $equipment);

        // The version guards rooms because the list is replaced (ADR-0037 D4): a concurrent room or
        // place write makes this flush fail rather than overwrite it.
        $this->providers->save($provider);
    }

    /** A malformed id is a place that does not exist (a tampered URL). */
    private static function serviceProviderId(string $value): ServiceProviderId
    {
        try {
            return ServiceProviderId::fromString($value);
        } catch (InvalidServiceProviderId $e) {
            throw ServiceProviderNotFound::create($e);
        }
    }

    /** A malformed room id is a room that does not exist (a tampered URL) — the same 404. */
    private static function roomId(string $value): RoomId
    {
        try {
            return RoomId::fromString($value);
        } catch (InvalidRoomId $e) {
            throw RoomNotFound::create($e);
        }
    }
}

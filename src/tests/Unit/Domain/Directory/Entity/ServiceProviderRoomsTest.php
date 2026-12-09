<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\Entity;

use App\Domain\Directory\Entity\Room;
use App\Domain\Directory\Entity\ServiceProvider;
use App\Domain\Directory\Exception\NotTheOwner;
use App\Domain\Directory\Exception\RoomNameTaken;
use App\Domain\Directory\Exception\RoomNotFound;
use App\Domain\Directory\Exception\TooManyRooms;
use App\Domain\Directory\ValueObject\Currency;
use App\Domain\Directory\ValueObject\GeoPoint;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\Price;
use App\Domain\Directory\ValueObject\ProviderAddress;
use App\Domain\Directory\ValueObject\ProviderDescription;
use App\Domain\Directory\ValueObject\ProviderKind;
use App\Domain\Directory\ValueObject\ProviderName;
use App\Domain\Directory\ValueObject\ProviderStatus;
use App\Domain\Directory\ValueObject\RoomArea;
use App\Domain\Directory\ValueObject\RoomCapacity;
use App\Domain\Directory\ValueObject\RoomEquipment;
use App\Domain\Directory\ValueObject\RoomId;
use App\Domain\Directory\ValueObject\RoomName;
use App\Domain\Directory\ValueObject\ServiceProviderId;
use PHPUnit\Framework\TestCase;

/** directory-rooms-equipment AC-6 … AC-12: the rooms of a place (D-14 … D-18). */
final class ServiceProviderRoomsTest extends TestCase
{
    private const string ANN = '0193a000-0000-7000-8000-000000000001';
    private const string BOB = '0193a000-0000-7000-8000-000000000002';
    private const string PLACE = '0193a000-0000-7000-8000-0000000000a1';

    private function ann(): OwnerId
    {
        return OwnerId::fromString(self::ANN);
    }

    private function bob(): OwnerId
    {
        return OwnerId::fromString(self::BOB);
    }

    private function roomId(int $n): RoomId
    {
        return RoomId::fromString(\sprintf('0193a000-0000-7000-8000-%012d', $n));
    }

    private function place(): ServiceProvider
    {
        return ServiceProvider::register(
            ServiceProviderId::fromString(self::PLACE),
            $this->ann(),
            0,
            ProviderKind::Studio,
            ProviderName::fromString('Sound Garage'),
            ProviderDescription::fromString('Two rooms.'),
            ProviderAddress::fromString('Första Långgatan 12, Göteborg'),
            GeoPoint::fromInput('57.699124', '11.94738'),
            null,
            false,
            null,
            false,
            null,
            false,
        );
    }

    private function add(ServiceProvider $place, int $n, string $name, ?OwnerId $by = null): void
    {
        $place->addRoom($by ?? $this->ann(), $this->roomId($n), RoomName::fromString($name), null, null, null, RoomEquipment::fromString(''));
    }

    private function fill(ServiceProvider $place, int $count): void
    {
        for ($i = 1; $i <= $count; ++$i) {
            $this->add($place, $i, 'Room '.$i);
        }
    }

    /**
     * @return list<string>
     */
    private function names(ServiceProvider $place): array
    {
        return array_map(static fn (Room $r): string => $r->name()->toString(), $place->rooms());
    }

    public function testANewPlaceHasNoRooms(): void
    {
        self::assertSame([], $this->place()->rooms());
    }

    public function testAddingARoomAppendsExactlyTheGivenValues(): void
    {
        $place = $this->place();
        $rate = Price::fromDecimal('250', Currency::SEK);

        $place->addRoom($this->ann(), $this->roomId(1), RoomName::fromString('Live room'), RoomArea::fromInt(25), RoomCapacity::fromInt(5), $rate, RoomEquipment::fromString("Kit\nBass rig"));
        $this->add($place, 2, 'Booth');

        $rooms = $place->rooms();
        self::assertCount(2, $rooms);
        self::assertTrue($rooms[0]->id()->equals($this->roomId(1)));
        self::assertSame('Live room', $rooms[0]->name()->toString());
        self::assertSame(25, $rooms[0]->area()?->toInt());
        self::assertSame(5, $rooms[0]->capacity()?->toInt());
        self::assertTrue($rate->equals($rooms[0]->hourlyRate() ?? self::fail('No rate.')));
        self::assertSame("Kit\nBass rig", $rooms[0]->equipment()->toString());
        self::assertSame('Booth', $rooms[1]->name()->toString());
        self::assertNull($rooms[1]->area());
        self::assertNull($rooms[1]->capacity());
        self::assertNull($rooms[1]->hourlyRate());
    }

    public function testRoomsKeepTheOrderAdded(): void
    {
        $place = $this->place();
        foreach (['Zulu', 'Alpha', 'Mike'] as $i => $name) {
            $this->add($place, $i + 1, $name);
        }

        self::assertSame(['Zulu', 'Alpha', 'Mike'], $this->names($place));
    }

    public function testRoomWritesWorkInEveryStatusAndChangeNothingElse(): void
    {
        $now = new \DateTimeImmutable('2026-12-01 10:00:00');

        foreach (['draft', 'published', 'withdrawn'] as $state) {
            $place = $this->place();
            if ('draft' !== $state) {
                $place->publish($this->ann(), $now);
            }
            if ('withdrawn' === $state) {
                $place->withdraw($this->ann());
            }
            $status = $place->status();
            $publishedAt = $place->publishedAt();
            $name = $place->name()->toString();

            $this->add($place, 1, 'Live room');
            $place->reviseRoom($this->ann(), $this->roomId(1), RoomName::fromString('Live'), null, null, null, RoomEquipment::fromString(''));
            $this->add($place, 2, 'Booth');
            $place->removeRoom($this->ann(), $this->roomId(1));

            self::assertSame(['Booth'], $this->names($place), $state);
            self::assertSame($status, $place->status(), $state);
            self::assertSame($publishedAt, $place->publishedAt(), $state);
            self::assertSame($name, $place->name()->toString(), $state);
        }

        self::assertSame(ProviderStatus::Withdrawn, $place->status());
    }

    public function testTheTwentiethRoomIsAcceptedAndTheTwentyFirstRefused(): void
    {
        $place = $this->place();
        $this->fill($place, ServiceProvider::MAX_ROOMS - 1);
        $this->add($place, 20, 'Room 20');
        self::assertCount(20, $place->rooms());
        $before = $place->rooms();

        try {
            $this->add($place, 21, 'Room 21');
            self::fail('Expected TooManyRooms.');
        } catch (TooManyRooms $e) {
            self::assertSame('This place already has 20 rooms — the most one place can hold.', $e->getMessage());
        }

        self::assertSame($before, $place->rooms());
    }

    public function testRoomCapIsTwenty(): void
    {
        self::assertSame(20, ServiceProvider::MAX_ROOMS);
    }

    public function testANameTakenIgnoringCaseIsRefusedOnAdd(): void
    {
        $place = $this->place();
        $this->add($place, 1, 'Live room');
        $before = $place->rooms();

        try {
            $this->add($place, 2, 'live ROOM');
            self::fail('Expected RoomNameTaken.');
        } catch (RoomNameTaken) {
            self::assertSame($before, $place->rooms());
        }
    }

    public function testRevisingARoomToAnotherRoomsNameIsRefused(): void
    {
        $place = $this->place();
        $this->add($place, 1, 'Live room');
        $this->add($place, 2, 'Booth');
        $before = $place->rooms();

        try {
            $place->reviseRoom($this->ann(), $this->roomId(2), RoomName::fromString('LIVE ROOM'), null, null, null, RoomEquipment::fromString(''));
            self::fail('Expected RoomNameTaken.');
        } catch (RoomNameTaken) {
            self::assertSame($before, $place->rooms());
        }
    }

    public function testARoomMayBeRenamedToADifferentSpellingOfItsOwnName(): void
    {
        $place = $this->place();
        $this->add($place, 1, 'Live room');

        $place->reviseRoom($this->ann(), $this->roomId(1), RoomName::fromString('Live Room'), null, null, null, RoomEquipment::fromString(''));

        self::assertSame(['Live Room'], $this->names($place));
    }

    public function testTheCapIsCheckedBeforeNameUniqueness(): void
    {
        $place = $this->place();
        $this->fill($place, ServiceProvider::MAX_ROOMS);

        $this->expectException(TooManyRooms::class);

        $this->add($place, 99, 'room 1');
    }

    public function testRevisingReplacesEveryFieldKeepsIdAndPositionAndLeavesOthersAlone(): void
    {
        $place = $this->place();
        $this->add($place, 1, 'First');
        $place->addRoom($this->ann(), $this->roomId(2), RoomName::fromString('Second'), RoomArea::fromInt(10), RoomCapacity::fromInt(3), Price::fromDecimal('100', Currency::EUR), RoomEquipment::fromString('Old gear'));
        $this->add($place, 3, 'Third');
        $others = [$place->rooms()[0], $place->rooms()[2]];

        $place->reviseRoom($this->ann(), $this->roomId(2), RoomName::fromString('Renamed'), RoomArea::fromInt(40), null, null, RoomEquipment::fromString('New gear'));

        $rooms = $place->rooms();
        self::assertSame(['First', 'Renamed', 'Third'], $this->names($place));
        self::assertTrue($rooms[1]->id()->equals($this->roomId(2)));
        self::assertSame(40, $rooms[1]->area()?->toInt());
        self::assertNull($rooms[1]->capacity(), 'A null capacity clears it.');
        self::assertNull($rooms[1]->hourlyRate(), 'A null rate clears it.');
        self::assertSame('New gear', $rooms[1]->equipment()->toString());
        self::assertSame($others[0], $rooms[0]);
        self::assertSame($others[1], $rooms[2]);
    }

    public function testRevisingAnUnknownRoomIsRefusedAndChangesNothing(): void
    {
        $place = $this->place();
        $this->add($place, 1, 'Live room');
        $before = $place->rooms();

        try {
            $place->reviseRoom($this->ann(), $this->roomId(9), RoomName::fromString('X'), null, null, null, RoomEquipment::fromString(''));
            self::fail('Expected RoomNotFound.');
        } catch (RoomNotFound) {
            self::assertSame($before, $place->rooms());
        }
    }

    public function testRemovingARoomKeepsTheOthersInOrder(): void
    {
        $place = $this->place();
        $this->fill($place, 4);

        $place->removeRoom($this->ann(), $this->roomId(2));

        self::assertSame(['Room 1', 'Room 3', 'Room 4'], $this->names($place));
        self::assertSame([0, 1, 2], array_keys($place->rooms()));
    }

    public function testRemovingAnAbsentRoomIsANoOpThatLeavesTheListIdentical(): void
    {
        $place = $this->place();
        $this->fill($place, 2);
        $before = $place->rooms();

        $place->removeRoom($this->ann(), $this->roomId(9));

        self::assertSame($before, $place->rooms());
    }

    public function testBobIsRefusedByOwnershipBeforeAnythingElse(): void
    {
        $place = $this->place();
        $this->fill($place, ServiceProvider::MAX_ROOMS);
        $before = $place->rooms();

        $attempts = [
            'add at the cap' => fn () => $this->add($place, 99, 'Brand new', $this->bob()),
            'add a duplicate name' => fn () => $this->add($place, 98, 'Room 1', $this->bob()),
            'revise an unknown room' => fn () => $place->reviseRoom($this->bob(), $this->roomId(900), RoomName::fromString('X'), null, null, null, RoomEquipment::fromString('')),
            'revise a real room to a taken name' => fn () => $place->reviseRoom($this->bob(), $this->roomId(1), RoomName::fromString('Room 2'), null, null, null, RoomEquipment::fromString('')),
            'remove a real room' => fn () => $place->removeRoom($this->bob(), $this->roomId(1)),
            'remove an unknown room' => fn () => $place->removeRoom($this->bob(), $this->roomId(900)),
        ];

        foreach ($attempts as $label => $attempt) {
            try {
                $attempt();
                self::fail($label.': expected NotTheOwner.');
            } catch (NotTheOwner) {
                self::assertSame($before, $place->rooms(), $label);
            }
        }
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\Entity;

use App\Domain\Directory\Entity\ServiceProvider;
use App\Domain\Directory\Exception\NotTheOwner;
use App\Domain\Directory\Exception\PhotoNotFound;
use App\Domain\Directory\Exception\TooManyPhotos;
use App\Domain\Directory\ValueObject\GeoPoint;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\Photo;
use App\Domain\Directory\ValueObject\ProviderAddress;
use App\Domain\Directory\ValueObject\ProviderDescription;
use App\Domain\Directory\ValueObject\ProviderKind;
use App\Domain\Directory\ValueObject\ProviderName;
use App\Domain\Directory\ValueObject\ProviderStatus;
use App\Domain\Directory\ValueObject\RoomEquipment;
use App\Domain\Directory\ValueObject\RoomId;
use App\Domain\Directory\ValueObject\RoomName;
use App\Domain\Directory\ValueObject\ServiceProviderId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** place-photos AC-3: the photo methods of a place (D-2, D-26, D-27, D-28). */
final class ServiceProviderPhotosTest extends TestCase
{
    private function ann(): OwnerId
    {
        return OwnerId::fromString('0193a000-0000-7000-8000-000000000001');
    }

    private function bob(): OwnerId
    {
        return OwnerId::fromString('0193a000-0000-7000-8000-000000000002');
    }

    private static function roomId(int $n): RoomId
    {
        return RoomId::fromString(\sprintf('0193a000-0000-7000-8000-%012d', $n));
    }

    private static function photo(int $n): Photo
    {
        return Photo::of(\sprintf('%032x', $n), 100 + $n, 200 + $n);
    }

    /** @return list<int> the photos' numbers, the cover first */
    private static function order(ServiceProvider $place): array
    {
        return array_map(static fn (Photo $photo): int => (int) hexdec($photo->key()), $place->photos()->toList());
    }

    /** @return iterable<string, array{ProviderStatus}> */
    public static function states(): iterable
    {
        foreach (ProviderStatus::cases() as $status) {
            yield $status->name => [$status];
        }
    }

    /** A place with one room and `$photos` photos, brought to the status through its own methods. */
    private function place(ProviderStatus $status = ProviderStatus::Draft, int $photos = 3): ServiceProvider
    {
        $place = ServiceProvider::register(
            ServiceProviderId::fromString('0193a000-0000-7000-8000-0000000000a1'),
            $this->ann(),
            0,
            ProviderKind::Studio,
            ProviderName::fromString('Sound Garage'),
            ProviderDescription::fromString('Two rooms.'),
            ProviderAddress::fromString('Gatan 1'),
            GeoPoint::fromInput('57.7', '11.9'),
            null,
            false,
            null,
            false,
            null,
            false,
        );
        $place->addRoom($this->ann(), self::roomId(1), RoomName::fromString('Red'), null, null, null, RoomEquipment::fromString(''));

        for ($n = 1; $n <= $photos; ++$n) {
            $place->addPhoto($this->ann(), self::photo($n));
        }

        if (ProviderStatus::Draft !== $status) {
            $place->publish($this->ann(), new \DateTimeImmutable('2026-12-26 10:00:00+00:00'));
        }

        if (ProviderStatus::Withdrawn === $status) {
            $place->withdraw($this->ann());
        }

        if (ProviderStatus::TakenDown === $status) {
            $place->takeDown(new \DateTimeImmutable('2026-12-26 11:00:00+00:00'));
        }

        self::assertSame($status, $place->status());

        return $place;
    }

    /**
     * Every property but the photos, by identity: what Doctrine compares (D-27).
     *
     * @return array<string, mixed>
     */
    private static function everythingElse(ServiceProvider $place): array
    {
        $values = [];

        foreach ((new \ReflectionClass($place))->getProperties() as $property) {
            if (!$property->isStatic() && 'photos' !== $property->getName()) {
                $values[$property->getName()] = $property->getValue($place);
            }
        }

        return $values;
    }

    #[DataProvider('states')]
    public function testTheOwnerAddsRemovesAndChangesTheCoverInEveryStatusAndNothingElseMoves(ProviderStatus $status): void
    {
        $place = $this->place($status);
        $before = self::everythingElse($place);

        $place->addPhoto($this->ann(), self::photo(4));
        self::assertSame([1, 2, 3, 4], self::order($place));

        $place->makePhotoCover($this->ann(), self::photo(3)->key());
        self::assertSame([3, 1, 2, 4], self::order($place));

        $removed = $place->removePhoto($this->ann(), self::photo(3)->key());
        self::assertSame(self::photo(3)->key(), $removed?->key());
        self::assertSame([1, 2, 4], self::order($place));

        self::assertSame($before, self::everythingElse($place));
    }

    #[DataProvider('states')]
    public function testAModeratorRemovesAPhotoInEveryStatusAndNothingElseMoves(ProviderStatus $status): void
    {
        $place = $this->place($status);
        $before = self::everythingElse($place);

        $removed = $place->removePhotoAsModerator(self::photo(1)->key());

        self::assertSame(self::photo(1)->key(), $removed?->key());
        self::assertSame([2, 3], self::order($place));
        self::assertSame($before, self::everythingElse($place));
    }

    public function testAnEleventhPhotoIsRefusedAndThePlaceKeepsItsList(): void
    {
        $place = $this->place(photos: 10);
        $photos = $place->photos();

        try {
            $place->addPhoto($this->ann(), self::photo(11));
            self::fail('An eleventh photo was accepted.');
        } catch (TooManyPhotos) {
        }

        self::assertSame($photos, $place->photos());
    }

    public function testRemovingAPhotoThatIsNotThereAssignsNothing(): void
    {
        $place = $this->place();
        $photos = $place->photos();

        self::assertNull($place->removePhoto($this->ann(), self::photo(9)->key()));
        self::assertNull($place->removePhotoAsModerator(self::photo(9)->key()));
        self::assertSame($photos, $place->photos());
    }

    public function testMakingTheCoverTheCoverAssignsNothing(): void
    {
        $place = $this->place();
        $photos = $place->photos();

        $place->makePhotoCover($this->ann(), self::photo(1)->key());

        self::assertSame($photos, $place->photos());
    }

    public function testMakingAPhotoThatIsNotThereTheCoverIsRefused(): void
    {
        $this->expectException(PhotoNotFound::class);

        $this->place()->makePhotoCover($this->ann(), self::photo(9)->key());
    }

    /**
     * Each call would be refused, or do nothing, for the owner too: ownership is answered first.
     *
     * @return iterable<string, array{\Closure(ServiceProvider, OwnerId): mixed}>
     */
    public static function strangersAttempts(): iterable
    {
        yield 'add to a full place' => [static fn (ServiceProvider $p, OwnerId $by) => $p->addPhoto($by, self::photo(11))];
        yield 'add a repeated key' => [static fn (ServiceProvider $p, OwnerId $by) => $p->addPhoto($by, self::photo(1))];
        yield 'remove' => [static fn (ServiceProvider $p, OwnerId $by) => $p->removePhoto($by, self::photo(1)->key())];
        yield 'remove an unknown key' => [static fn (ServiceProvider $p, OwnerId $by) => $p->removePhoto($by, self::photo(99)->key())];
        yield 'make cover' => [static fn (ServiceProvider $p, OwnerId $by) => $p->makePhotoCover($by, self::photo(2)->key())];
        yield 'make an unknown key the cover' => [static fn (ServiceProvider $p, OwnerId $by) => $p->makePhotoCover($by, self::photo(99)->key())];
    }

    /** @param \Closure(ServiceProvider, OwnerId): mixed $attempt */
    #[DataProvider('strangersAttempts')]
    public function testSomeoneElseIsRefusedAsNotTheOwnerBeforeAnythingElse(\Closure $attempt): void
    {
        $place = $this->place(photos: 10);
        $photos = $place->photos();

        try {
            $attempt($place, $this->bob());
            self::fail('Expected NotTheOwner.');
        } catch (NotTheOwner) {
        }

        self::assertSame($photos, $place->photos());
    }

    public function testTheOtherMethodsKeepThePhotos(): void
    {
        $place = $this->place();
        $photos = $place->photos();
        $now = new \DateTimeImmutable('2026-12-26 12:00:00+00:00');

        $place->revise($this->ann(), ProviderKind::Shop, ProviderName::fromString('Shop'), ProviderDescription::fromString(''), ProviderAddress::fromString('Gatan 2'), GeoPoint::fromInput('1', '1'), null, false, null, false, null, false);
        $place->publish($this->ann(), $now);
        $place->withdraw($this->ann());
        self::assertTrue($place->takeDown($now));
        self::assertTrue($place->reinstate());
        $place->addRoom($this->ann(), self::roomId(2), RoomName::fromString('Blue'), null, null, null, RoomEquipment::fromString(''));
        $place->reviseRoom($this->ann(), self::roomId(2), RoomName::fromString('Green'), null, null, null, RoomEquipment::fromString(''));
        $place->removeRoom($this->ann(), self::roomId(2));

        self::assertSame($photos, $place->photos());
    }
}

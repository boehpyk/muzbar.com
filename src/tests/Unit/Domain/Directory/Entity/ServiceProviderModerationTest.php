<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\Entity;

use App\Domain\Directory\Entity\ServiceProvider;
use App\Domain\Directory\Exception\NotTheOwner;
use App\Domain\Directory\Exception\ServiceProviderNotPublished;
use App\Domain\Directory\Exception\ServiceProviderTakenDown;
use App\Domain\Directory\ValueObject\GeoPoint;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\ProviderAddress;
use App\Domain\Directory\ValueObject\ProviderDescription;
use App\Domain\Directory\ValueObject\ProviderKind;
use App\Domain\Directory\ValueObject\ProviderName;
use App\Domain\Directory\ValueObject\ProviderStatus;
use App\Domain\Directory\ValueObject\RoomEquipment;
use App\Domain\Directory\ValueObject\RoomId;
use App\Domain\Directory\ValueObject\RoomName;
use App\Domain\Directory\ValueObject\ServiceProviderId;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/** admin-moderation AC-23: D-23 (take down), D-24 (the owner cannot leave it), D-25 (reinstate), every status. */
final class ServiceProviderModerationTest extends TestCase
{
    private const string ANN = '0193a000-0000-7000-8000-000000000001';
    private const string BOB = '0193a000-0000-7000-8000-000000000002';

    private function t(int $plusSeconds = 0): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-21 10:00:00', new \DateTimeZone('UTC'))->modify(\sprintf('%+d seconds', $plusSeconds));
    }

    private function ann(): OwnerId
    {
        return OwnerId::fromString(self::ANN);
    }

    private function inStatus(ProviderStatus $status): ServiceProvider
    {
        $place = ServiceProvider::register(
            ServiceProviderId::fromString('0193a000-0000-7000-8000-0000000000a1'),
            $this->ann(),
            0,
            ProviderKind::Studio,
            ProviderName::fromString('Sound Garage'),
            ProviderDescription::fromString('Two rooms.'),
            ProviderAddress::fromString('Första Långgatan 12, Göteborg'),
            GeoPoint::fromInput('57.699124', '11.94738'),
            null, false, null, false, null, false,
        );

        if (ProviderStatus::Draft !== $status) {
            $place->publish($this->ann(), $this->t());
        }
        if (ProviderStatus::Withdrawn === $status) {
            $place->withdraw($this->ann());
        }
        if (ProviderStatus::TakenDown === $status) {
            $place->takeDown($this->t(60));
        }

        return $place;
    }

    #[TestWith(['published'])]
    #[TestWith(['withdrawn'])]
    public function testAPublishedOrWithdrawnPlaceIsTakenDownAtTheGivenInstant(string $from): void
    {
        $place = $this->inStatus(ProviderStatus::from($from));

        self::assertTrue($place->takeDown($this->t(100)));
        self::assertSame(ProviderStatus::TakenDown, $place->status());
        self::assertEquals($this->t(100), $place->takenDownAt());
        self::assertEquals($this->t(), $place->publishedAt());
    }

    public function testADraftIsRefusedAndUnchanged(): void
    {
        $place = $this->inStatus(ProviderStatus::Draft);

        try {
            $place->takeDown($this->t());
            self::fail('A draft was taken down.');
        } catch (ServiceProviderNotPublished $e) {
            self::assertSame('Only a place that was published can be taken down.', $e->getMessage());
        }
        self::assertSame(ProviderStatus::Draft, $place->status());
        self::assertNull($place->takenDownAt());
    }

    public function testTakingDownATakenDownPlaceIsANoOpKeepingTheFirstInstant(): void
    {
        $place = $this->inStatus(ProviderStatus::TakenDown);

        self::assertFalse($place->takeDown($this->t(500)));
        self::assertEquals($this->t(60), $place->takenDownAt());
    }

    public function testTheOwnerCannotPublishATakenDownPlace(): void
    {
        $place = $this->inStatus(ProviderStatus::TakenDown);

        $this->expectException(ServiceProviderTakenDown::class);
        $this->expectExceptionMessage(ServiceProviderTakenDown::MESSAGE);
        $place->publish($this->ann(), $this->t(200));
    }

    public function testSomeoneElsesPublishIsStillNotTheOwnerFirst(): void
    {
        $place = $this->inStatus(ProviderStatus::TakenDown);

        $this->expectException(NotTheOwner::class);
        $place->publish(OwnerId::fromString(self::BOB), $this->t());
    }

    public function testTheOwnersWithdrawOfATakenDownPlaceIsANoOp(): void
    {
        $place = $this->inStatus(ProviderStatus::TakenDown);

        $place->withdraw($this->ann());

        self::assertSame(ProviderStatus::TakenDown, $place->status());
    }

    public function testTheOwnerMayReviseAndWriteRoomsAndItStaysTakenDown(): void
    {
        $place = $this->inStatus(ProviderStatus::TakenDown);

        $place->revise($this->ann(), ProviderKind::Shop, ProviderName::fromString('Renamed'), ProviderDescription::fromString('x'), ProviderAddress::fromString('Somewhere 1'), GeoPoint::fromInput('1', '2'), null, false, null, false, null, false);
        $place->addRoom($this->ann(), RoomId::fromString('0193a000-0000-7000-8000-0000000000f1'), RoomName::fromString('Room A'), null, null, null, RoomEquipment::fromString(''));

        self::assertSame(ProviderStatus::TakenDown, $place->status());
        self::assertCount(1, $place->rooms());
    }

    public function testReinstateGoesToWithdrawnNeverPublishedAndKeepsTheInstant(): void
    {
        $place = $this->inStatus(ProviderStatus::TakenDown);

        self::assertTrue($place->reinstate());
        self::assertSame(ProviderStatus::Withdrawn, $place->status());
        self::assertEquals($this->t(60), $place->takenDownAt());

        $place->publish($this->ann(), $this->t(300));
        self::assertSame(ProviderStatus::Published, $place->status());
    }

    #[TestWith(['draft'])]
    #[TestWith(['published'])]
    #[TestWith(['withdrawn'])]
    public function testReinstatingAnythingNotTakenDownIsANoOp(string $status): void
    {
        $place = $this->inStatus(ProviderStatus::from($status));

        self::assertFalse($place->reinstate());
        self::assertSame(ProviderStatus::from($status), $place->status());
    }

    public function testTheLabelNeverShowsTheBackingString(): void
    {
        self::assertSame('Taken down by a moderator', ProviderStatus::TakenDown->label());
    }
}

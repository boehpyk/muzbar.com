<?php

declare(strict_types=1);

namespace App\Tests\Integration\Directory;

use App\Domain\Directory\Entity\ServiceProvider;
use App\Domain\Directory\Port\ServiceProviderRepository;
use App\Domain\Directory\ValueObject\Currency;
use App\Domain\Directory\ValueObject\GeoPoint;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\Price;
use App\Domain\Directory\ValueObject\ProviderAddress;
use App\Domain\Directory\ValueObject\ProviderDescription;
use App\Domain\Directory\ValueObject\ProviderKind;
use App\Domain\Directory\ValueObject\ProviderName;
use App\Domain\Directory\ValueObject\RoomArea;
use App\Domain\Directory\ValueObject\RoomCapacity;
use App\Domain\Directory\ValueObject\RoomEquipment;
use App\Domain\Directory\ValueObject\RoomId;
use App\Domain\Directory\ValueObject\RoomName;
use App\Infrastructure\Directory\Persistence\Doctrine\DoctrineServiceProviderRepository;
use App\Tests\Fixture\QueryRecordingStatement;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * directory-rooms-equipment AC-13 … AC-16: the `rooms` jsonb column — the round trip through a
 * fresh EntityManager state, the stored shape, `version` seeing every room write, and loud hydration.
 */
final class RoomPersistenceTest extends KernelTestCase
{
    private const string OWNER = '0193a1b2-0000-7000-8000-000000000001';
    private const string LIVE = '0193a1b2-0000-7000-8000-0000000000a1';
    private const string BOOTH = '0193a1b2-0000-7000-8000-0000000000a2';

    private EntityManagerInterface $em;
    private Connection $db;
    private ServiceProviderRepository $repository;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->em = $em;
        $this->db = $db;
        $this->repository = new DoctrineServiceProviderRepository($em);
    }

    private function owner(): OwnerId
    {
        return OwnerId::fromString(self::OWNER);
    }

    private function savedPlace(): ServiceProvider
    {
        $place = ServiceProvider::register(
            $this->repository->nextIdentity(),
            $this->owner(),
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
        $this->repository->save($place);

        return $place;
    }

    private function addLive(ServiceProvider $place): void
    {
        $place->addRoom(
            $this->owner(),
            RoomId::fromString(self::LIVE),
            RoomName::fromString('Live room'),
            RoomArea::fromInt(25),
            RoomCapacity::fromInt(5),
            Price::fromDecimal('250', Currency::SEK),
            RoomEquipment::fromString("Yamaha Stage Custom kit\nAmpeg SVT bass rig"),
        );
    }

    private function addBooth(ServiceProvider $place): void
    {
        $place->addRoom($this->owner(), RoomId::fromString(self::BOOTH), RoomName::fromString('Booth'), null, null, null, RoomEquipment::fromString(''));
    }

    private function versionOf(ServiceProvider $place): int
    {
        $version = $this->db->fetchOne('SELECT version FROM directory_service_provider WHERE id = ?', [$place->id()->toString()]);
        self::assertIsInt($version);

        return $version;
    }

    private function storedRooms(ServiceProvider $place): string
    {
        $rooms = $this->db->fetchOne('SELECT rooms FROM directory_service_provider WHERE id = ?', [$place->id()->toString()]);
        self::assertIsString($rooms);

        return $rooms;
    }

    public function testRoomsReloadEqualAndInOrderFromAFreshIdentityMap(): void
    {
        $place = $this->savedPlace();
        $this->addLive($place);
        $this->addBooth($place);
        $this->repository->save($place);

        $this->em->clear();
        $loaded = $this->repository->find($place->id());

        self::assertNotNull($loaded);
        self::assertNotSame($place, $loaded);
        $rooms = $loaded->rooms();
        self::assertCount(2, $rooms);
        self::assertTrue($rooms[0]->id()->equals(RoomId::fromString(self::LIVE)));
        self::assertSame('Live room', $rooms[0]->name()->toString());
        self::assertSame(25, $rooms[0]->area()?->toInt());
        self::assertSame(5, $rooms[0]->capacity()?->toInt());
        self::assertTrue(Price::fromMinorUnits(25000, Currency::SEK)->equals($rooms[0]->hourlyRate() ?? self::fail('The rate was lost.')));
        self::assertSame("Yamaha Stage Custom kit\nAmpeg SVT bass rig", $rooms[0]->equipment()->toString());
        self::assertTrue($rooms[1]->id()->equals(RoomId::fromString(self::BOOTH)));
        self::assertSame('Booth', $rooms[1]->name()->toString());
        self::assertNull($rooms[1]->area());
        self::assertNull($rooms[1]->capacity());
        self::assertNull($rooms[1]->hourlyRate());
        self::assertSame('', $rooms[1]->equipment()->toString());
    }

    public function testTheStoredColumnHasTheDocumentedShape(): void
    {
        $place = $this->savedPlace();
        $this->addLive($place);
        $this->addBooth($place);
        $this->repository->save($place);

        // assertEquals, not assertSame: jsonb does not keep key order.
        self::assertEquals(
            [
                ['id' => self::LIVE, 'name' => 'Live room', 'area' => 25, 'capacity' => 5, 'rate' => ['amount' => 25000, 'currency' => 'SEK'], 'equipment' => "Yamaha Stage Custom kit\nAmpeg SVT bass rig"],
                ['id' => self::BOOTH, 'name' => 'Booth', 'area' => null, 'capacity' => null, 'rate' => null, 'equipment' => ''],
            ],
            json_decode($this->storedRooms($place), true, 512, \JSON_THROW_ON_ERROR),
        );
    }

    public function testTheRoomsColumnIsJsonbNotNullWithNoDefault(): void
    {
        $column = $this->db->fetchAssociative(
            "SELECT data_type, is_nullable, column_default FROM information_schema.columns WHERE table_schema = 'public' AND table_name = 'directory_service_provider' AND column_name = 'rooms'",
        );

        self::assertIsArray($column);
        self::assertSame('jsonb', $column['data_type']);
        self::assertSame('NO', $column['is_nullable']);
        self::assertNull($column['column_default']);
    }

    public function testAnAddARevisionAndARemovalEachRaiseTheVersionByOne(): void
    {
        $place = $this->savedPlace();
        $version = $this->versionOf($place);
        self::assertSame(1, $version);

        $this->addLive($place);
        $this->repository->save($place);
        self::assertSame($version + 1, $this->versionOf($place), 'add');

        $place->reviseRoom($this->owner(), RoomId::fromString(self::LIVE), RoomName::fromString('Big room'), null, null, null, RoomEquipment::fromString(''));
        $this->repository->save($place);
        self::assertSame($version + 2, $this->versionOf($place), 'revise');

        $place->removeRoom($this->owner(), RoomId::fromString(self::LIVE));
        $this->repository->save($place);
        self::assertSame($version + 3, $this->versionOf($place), 'remove');
        self::assertSame([], json_decode($this->storedRooms($place), true, 512, \JSON_THROW_ON_ERROR));
    }

    public function testRemovingARoomThatIsNotThereIssuesNoUpdateAndKeepsTheVersion(): void
    {
        $place = $this->savedPlace();
        $this->addBooth($place);
        $this->repository->save($place);
        $version = $this->versionOf($place);
        $this->em->clear();
        $loaded = $this->repository->find($place->id());
        self::assertNotNull($loaded);

        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);
        QueryRecordingStatement::install($pdo);
        try {
            $loaded->removeRoom($this->owner(), RoomId::fromString(self::LIVE));
            $this->repository->save($loaded);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        self::assertSame([], array_values(array_filter($sql, static fn (string $s): bool => 1 === preg_match('/^\s*(UPDATE|INSERT|DELETE)/i', $s))), 'A no-op writes nothing.');
        self::assertSame($version, $this->versionOf($place));

        // Control: the recorder does see a real room write.
        QueryRecordingStatement::install($pdo);
        try {
            $loaded->removeRoom($this->owner(), RoomId::fromString(self::BOOTH));
            $this->repository->save($loaded);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }
        self::assertNotSame([], array_filter($sql, static fn (string $s): bool => str_starts_with(ltrim($s), 'UPDATE')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function corruptRooms(): iterable
    {
        $room = ['id' => self::LIVE, 'name' => 'Live room', 'area' => 25, 'capacity' => 5, 'rate' => ['amount' => 25000, 'currency' => 'SEK'], 'equipment' => ''];

        yield 'a currency no longer on the list' => [json_encode([[...$room, 'rate' => ['amount' => 25000, 'currency' => 'UAH']]], \JSON_THROW_ON_ERROR)];
        yield 'an unknown key' => [json_encode([[...$room, 'colour' => 'red']], \JSON_THROW_ON_ERROR)];
        yield 'a missing key' => [json_encode([array_diff_key($room, ['equipment' => 1])], \JSON_THROW_ON_ERROR)];
        yield 'a 61-character name' => [json_encode([[...$room, 'name' => str_repeat('a', 61)]], \JSON_THROW_ON_ERROR)];
        yield 'a malformed room id' => [json_encode([[...$room, 'id' => 'not-a-uuid']], \JSON_THROW_ON_ERROR)];
        yield 'an area as text' => [json_encode([[...$room, 'area' => '25']], \JSON_THROW_ON_ERROR)];
        yield 'an object instead of a list' => [json_encode(['a' => $room], \JSON_THROW_ON_ERROR)];
        yield 'a good room beside a bad one' => [json_encode([$room, [...$room, 'id' => '0193a1b2-0000-7000-8000-0000000000a9', 'name' => str_repeat('a', 61)]], \JSON_THROW_ON_ERROR)];
    }

    #[DataProvider('corruptRooms')]
    public function testAStoredRoomThatIsNoLongerValidFailsToHydrateNamingTheType(string $json): void
    {
        $place = $this->savedPlace();
        $this->db->executeStatement('UPDATE directory_service_provider SET rooms = CAST(? AS jsonb) WHERE id = ?', [$json, $place->id()->toString()]);
        $this->em->clear();

        try {
            $this->repository->find($place->id());
            self::fail('Expected the place to fail to hydrate.');
        } catch (ValueNotConvertible $e) {
            self::assertStringContainsString('directory_room_list', $e->getMessage());
        }
    }

    public function testARowStoredAsAnEmptyListLoadsWithNoRooms(): void
    {
        $place = $this->savedPlace();
        $this->db->executeStatement("UPDATE directory_service_provider SET rooms = '[]' WHERE id = ?", [$place->id()->toString()]);
        $this->em->clear();

        $loaded = $this->repository->find($place->id());

        self::assertNotNull($loaded);
        self::assertSame([], $loaded->rooms());
    }
}

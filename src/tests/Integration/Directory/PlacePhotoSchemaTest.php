<?php

declare(strict_types=1);

namespace App\Tests\Integration\Directory;

use App\Domain\Directory\Port\ServiceProviderRepository;
use App\Domain\Directory\ValueObject\Photo;
use App\Infrastructure\Directory\Persistence\Doctrine\DbalPlaces;
use App\Tests\Factory\DirectoryFactory;
use App\Tests\Support\ClearsMediaDir;
use App\Tests\Support\PlacePhotoRows;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Exception\ValueNotConvertible;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** place-photos AC-24: the `photos` column, loud hydration, and `version` seeing every photo write. */
final class PlacePhotoSchemaTest extends KernelTestCase
{
    use ClearsMediaDir;
    use PlacePhotoRows;

    private Connection $db;
    private EntityManagerInterface $em;

    protected function setUp(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->db = $db;
        $this->em = $em;
    }

    private function repository(): ServiceProviderRepository
    {
        $repository = self::getContainer()->get(ServiceProviderRepository::class);
        self::assertInstanceOf(ServiceProviderRepository::class, $repository);

        return $repository;
    }

    public function testTheColumnIsJsonbNotNullWithAnEmptyListAsDefault(): void
    {
        $column = $this->db->fetchAssociative("SELECT data_type, is_nullable, column_default FROM information_schema.columns WHERE table_name = 'directory_service_provider' AND column_name = 'photos'");

        self::assertSame(['data_type' => 'jsonb', 'is_nullable' => 'NO', 'column_default' => "'[]'::jsonb"], $column);
    }

    public function testTheMappingAndTheMigratedTableDoNotDiffer(): void
    {
        $sql = (new SchemaTool($this->em))->getUpdateSchemaSql($this->em->getMetadataFactory()->getAllMetadata());

        self::assertSame([], array_values(array_filter($sql, static fn (string $s): bool => str_contains($s, 'directory_service_provider'))));
    }

    /** The previous image, between the migration and the deploy or after a rollback. */
    public function testAnInsertThatDoesNotNameTheColumnWorks(): void
    {
        $id = DirectoryFactory::createOne()->id()->toString();
        $columns = $this->db->fetchFirstColumn("SELECT column_name FROM information_schema.columns WHERE table_name = 'directory_service_provider' AND column_name NOT IN ('id', 'photos')");
        $list = implode(', ', array_map(static fn (mixed $c): string => \is_string($c) ? $c : '', $columns));
        $copy = '0193a1b2-0000-7000-8000-0000000000c1';

        $this->db->executeStatement("INSERT INTO directory_service_provider (id, $list) SELECT '$copy', $list FROM directory_service_provider WHERE id = ?", [$id]);

        self::assertSame([], $this->keysOf($copy));
    }

    public function testEveryPhotoWriteRaisesTheVersionByExactlyOne(): void
    {
        $place = DirectoryFactory::createOne();
        $id = $place->id()->toString();
        $a = Photo::of(self::newKey(), 800, 600);
        $b = Photo::of(self::newKey(), 600, 800);
        $version = $this->versionOf($id);

        foreach ([
            static fn () => $place->addPhoto($place->ownerId(), $a),
            static fn () => $place->addPhoto($place->ownerId(), $b),
            static fn () => $place->makePhotoCover($place->ownerId(), $b->key()),
            static fn () => $place->removePhoto($place->ownerId(), $a->key()),
            static fn () => $place->removePhotoAsModerator($b->key()),
        ] as $write) {
            $write();
            $this->repository()->save($place);
            self::assertSame(++$version, $this->versionOf($id));
        }
    }

    public function testThePhotosRoundTripInOrder(): void
    {
        $place = DirectoryFactory::createOne();
        $a = Photo::of(self::newKey(), 800, 600);
        $b = Photo::of(self::newKey(), 600, 800);
        $place->addPhoto($place->ownerId(), $a);
        $place->addPhoto($place->ownerId(), $b);
        $this->repository()->save($place);
        $this->em->clear();

        $loaded = $this->repository()->find($place->id());

        self::assertNotNull($loaded);
        self::assertEquals([$a, $b], $loaded->photos()->toList());
    }

    /** @return iterable<string, array{string}> */
    public static function malformed(): iterable
    {
        $key = str_repeat('a', 32);
        $photo = '{"key":"'.$key.'","width":1,"height":1}';
        yield 'not a list' => ['{"key":"x"}'];
        yield 'a missing field' => ['[{"key":"'.$key.'","width":1}]'];
        yield 'an extra field' => ['[{"key":"'.$key.'","width":1,"height":1,"alt":"x"}]'];
        yield 'a text width' => ['[{"key":"'.$key.'","width":"1","height":1}]'];
        yield 'a bad key' => ['[{"key":"../x","width":1,"height":1}]'];
        yield 'one key twice' => ['['.$photo.','.$photo.']'];
        yield 'eleven' => ['['.implode(',', array_map(static fn (int $i): string => \sprintf('{"key":"%032x","width":1,"height":1}', $i), range(1, 11))).']'];
    }

    #[DataProvider('malformed')]
    public function testAMalformedStoredPhotoRefusesToLoadNamingTheType(string $json): void
    {
        $place = DirectoryFactory::createOne();
        $this->db->executeStatement('UPDATE directory_service_provider SET photos = ? WHERE id = ?', [$json, $place->id()->toString()]);
        $this->em->clear();
        $reader = self::getContainer()->get(DbalPlaces::class);
        self::assertInstanceOf(DbalPlaces::class, $reader);

        foreach ([
            fn () => $this->repository()->find($place->id()),
            static fn () => $reader->findOwned($place->id()->toString(), $place->ownerId()->toString()),
        ] as $read) {
            try {
                $read();
                self::fail('Loaded.');
            } catch (ValueNotConvertible $e) {
                self::assertStringContainsString('directory_photos', $e->getMessage());
            }
        }
    }
}

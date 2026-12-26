<?php

declare(strict_types=1);

namespace App\Tests\Integration\Directory;

use App\Domain\Directory\Port\PhotoFiles;
use App\Domain\Directory\ValueObject\Photo;
use App\Domain\Identity\Entity\User;
use App\Domain\Identity\ValueObject\Email;
use App\Infrastructure\Directory\Integration\DirectoryPersonalData;
use App\Infrastructure\Directory\Media\PlacePhotoFiles;
use App\Tests\Factory\DirectoryFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\ClearsMediaDir;
use App\Tests\Support\PlacePhotoRows;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** place-photos AC-18: erasure deletes a person's place photos, files first (ADR-0047 decision 4). */
final class PlacePhotoErasureTest extends KernelTestCase
{
    use ClearsMediaDir;
    use PlacePhotoRows;

    private Connection $db;
    private User $ann;
    private User $bob;

    protected function setUp(): void
    {
        $this->clearMediaDir();
        self::bootKernel();
        $this->db = $this->service(Connection::class);
        $this->ann = UserFactory::createOne(['email' => Email::fromString('ann@example.com')]);
        $this->bob = UserFactory::createOne(['email' => Email::fromString('bob@example.com')]);
    }

    protected function tearDown(): void
    {
        $this->clearMediaDir();
        parent::tearDown();
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }

    /** @return list<string> Bob's keys, after giving Ann photos in all four states */
    private function peoplesPhotos(): array
    {
        $anns = DirectoryFactory::new()->ownedBy($this->ann->id()->toString());
        foreach ([$anns, $anns->published(), $anns->withdrawn(), $anns->takenDown()] as $factory) {
            $this->givePhotos($factory->create()->id()->toString(), 2);
        }
        $anns->create(); // and one with no photo

        return $this->givePhotos(DirectoryFactory::new()->ownedBy($this->bob->id()->toString())->published()->create()->id()->toString(), 2);
    }

    private function annsPlaces(): int
    {
        $n = $this->db->fetchOne('SELECT count(*) FROM directory_service_provider WHERE owner_id = ?', [$this->ann->id()->toString()]);
        self::assertIsInt($n);

        return $n;
    }

    public function testErasingAPersonDeletesHerFilesInEveryStateBeforeHerRowsAndNobodyElses(): void
    {
        $bobs = $this->peoplesPhotos();
        $real = $this->service(PlacePhotoFiles::class);
        $rowsSeen = [];
        $files = $this->createStub(PhotoFiles::class);
        $files->method('discard')->willReturnCallback(function (Photo ...$photos) use ($real, &$rowsSeen): void {
            $rowsSeen[] = $this->annsPlaces();
            $real->discard(...$photos);
        });

        (new DirectoryPersonalData($this->db, $files))->eraseAllOf($this->ann->id());

        self::assertNotSame([], $rowsSeen);
        self::assertNotContains(0, $rowsSeen, 'The rows went before the files.');
        self::assertSame(0, $this->annsPlaces());
        self::assertSame(self::filesFor(...$bobs), self::placeFiles());
    }

    public function testAfterADatabaseFailureBehindTheFilesRunningItAgainFinishes(): void
    {
        $bobs = $this->peoplesPhotos();
        $holder = $this->service(DirectoryPersonalData::class);
        $rows = $this->annsPlaces();
        // Transactional DDL: DAMA rolls these back with everything else.
        $this->db->executeStatement("CREATE FUNCTION refuse_delete() RETURNS trigger AS \$\$ BEGIN RAISE EXCEPTION 'database down'; END \$\$ LANGUAGE plpgsql");
        $this->db->executeStatement('CREATE TRIGGER refuse_delete BEFORE DELETE ON directory_service_provider FOR EACH ROW EXECUTE FUNCTION refuse_delete()');

        try {
            $holder->eraseAllOf($this->ann->id());
            self::fail('The failure was swallowed.');
        } catch (\Doctrine\DBAL\Exception $e) {
            self::assertStringContainsString('database down', $e->getMessage());
        }
        self::assertSame($rows, $this->annsPlaces(), 'The rows are still there to be found.');
        self::assertSame(self::filesFor(...$bobs), self::placeFiles(), 'The files went first.');

        $this->db->executeStatement('DROP TRIGGER refuse_delete ON directory_service_provider');
        $holder->eraseAllOf($this->ann->id());

        self::assertSame(0, $this->annsPlaces());
        self::assertSame(self::filesFor(...$bobs), self::placeFiles());
    }

    /** One DAMA connection cannot race an upload, so this checks that the read takes the row lock. */
    public function testErasureReadsThePhotosUnderARowLock(): void
    {
        $this->peoplesPhotos();
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $this->service(DirectoryPersonalData::class)->eraseAllOf($this->ann->id());
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        $reads = array_values(array_filter($sql, static fn (string $q): bool => 1 === preg_match('/^\s*SELECT [^()]*\bphotos\b/', $q)));
        self::assertCount(1, $reads);
        self::assertStringContainsString('FOR UPDATE', $reads[0]);
    }
}

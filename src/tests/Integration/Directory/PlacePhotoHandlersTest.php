<?php

declare(strict_types=1);

namespace App\Tests\Integration\Directory;

use App\Application\Directory\Command\AddPhoto;
use App\Application\Directory\Command\MakePhotoCover;
use App\Application\Directory\Command\RemovePhoto;
use App\Application\Directory\Command\RemovePhotoAsModerator;
use App\Application\Directory\Handler\AddPhotoHandler;
use App\Application\Directory\Handler\MakePhotoCoverHandler;
use App\Application\Directory\Handler\RemovePhotoAsModeratorHandler;
use App\Application\Directory\Handler\RemovePhotoHandler;
use App\Domain\Directory\Entity\ServiceProvider;
use App\Domain\Directory\Exception\InvalidPhoto;
use App\Domain\Directory\Exception\NotTheOwner;
use App\Domain\Directory\Exception\ServiceProviderNotFound;
use App\Domain\Directory\Exception\TooManyPhotos;
use App\Domain\Directory\Port\PhotoFiles;
use App\Domain\Directory\Port\ServiceProviderRepository;
use App\Domain\Directory\ValueObject\OwnerId;
use App\Domain\Directory\ValueObject\Photo;
use App\Domain\Directory\ValueObject\ProviderName;
use App\Domain\Directory\ValueObject\RoomEquipment;
use App\Domain\Directory\ValueObject\RoomId;
use App\Domain\Directory\ValueObject\RoomName;
use App\Domain\Directory\ValueObject\ServiceProviderId;
use App\Infrastructure\Directory\Media\PlacePhotoFiles;
use App\Infrastructure\Directory\Persistence\Doctrine\DoctrineServiceProviderRepository;
use App\Infrastructure\Media\MediaStore;
use App\Tests\Factory\DirectoryFactory;
use App\Tests\Fixture\RecordingLogger;
use App\Tests\Support\BuildsImages;
use App\Tests\Support\ClearsMediaDir;
use App\Tests\Support\PlacePhotoRows;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManager;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\OptimisticLockException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * place-photos AC-19, AC-21, AC-22 at the handlers, against the real database, real GD and real files.
 * `keep`, `discard`, `find` and `save` go into one ordered log. DAMA has one connection, so another
 * request is interleaved: it writes while this one is "decoding" (inside `keep()`).
 */
final class PlacePhotoHandlersTest extends KernelTestCase
{
    use BuildsImages;
    use ClearsMediaDir;
    use PlacePhotoRows;

    private Connection $db;
    private EntityManagerInterface $em;
    /** @var \ArrayObject<int, string> */
    private \ArrayObject $calls;
    private PhotoFiles $files;
    private ServiceProviderRepository $providers;
    private ?\Closure $whileDecoding = null;
    private ?\Throwable $saveFails = null;

    protected function setUp(): void
    {
        $this->clearMediaDir();
        self::bootKernel();
        $this->db = $this->service(Connection::class);
        $this->em = $this->service(EntityManagerInterface::class);
        $this->calls = new \ArrayObject();
        $this->files = $this->recordingFiles($this->service(PlacePhotoFiles::class));
        $this->providers = $this->recordingRepository($this->service(ServiceProviderRepository::class));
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

    private function recordingFiles(PhotoFiles $inner): PhotoFiles
    {
        return new class($inner, $this->calls, fn () => null !== $this->whileDecoding ? ($this->whileDecoding)() : null) implements PhotoFiles {
            /** @param \ArrayObject<int, string> $calls */
            public function __construct(private PhotoFiles $inner, private \ArrayObject $calls, private \Closure $during)
            {
            }

            public function keep(string $uploadedFile): Photo
            {
                $this->calls[] = 'keep';
                $photo = $this->inner->keep($uploadedFile);
                ($this->during)();

                return $photo;
            }

            public function discard(Photo ...$photos): void
            {
                $this->calls[] = 'discard';
                $this->inner->discard(...$photos);
            }
        };
    }

    private function recordingRepository(ServiceProviderRepository $inner): ServiceProviderRepository
    {
        $double = $this->createStub(ServiceProviderRepository::class);
        $double->method('find')->willReturnCallback(function (ServiceProviderId $id) use ($inner): ?ServiceProvider {
            $this->calls[] = 'find';

            return $inner->find($id);
        });
        $double->method('save')->willReturnCallback(function (ServiceProvider $place) use ($inner): void {
            $this->calls[] = 'save';
            if (null !== $this->saveFails) {
                throw $this->saveFails;
            }
            $inner->save($place);
            $this->calls[] = 'saved';
        });

        return $double;
    }

    /** @return list<string> */
    private function calls(): array
    {
        return array_values($this->calls->getArrayCopy());
    }

    private function place(): ServiceProvider
    {
        return DirectoryFactory::new()->published()->create();
    }

    private function add(ServiceProvider $place, ?string $bytes = null, ?string $ownerId = null): void
    {
        // A request starts with an empty identity map.
        $this->em->clear();
        (new AddPhotoHandler($this->providers, $this->files))(new AddPhoto(
            $place->id()->toString(),
            $ownerId ?? $place->ownerId()->toString(),
            self::sourceFile($bytes ?? self::plain(60, 40)),
        ));
    }

    private function remove(ServiceProvider $place, string $key, string $who): void
    {
        $this->em->clear();
        if ('owner' === $who) {
            (new RemovePhotoHandler($this->providers, $this->files))(new RemovePhoto($place->id()->toString(), $place->ownerId()->toString(), $key));

            return;
        }
        (new RemovePhotoAsModeratorHandler($this->providers, $this->files))(new RemovePhotoAsModerator($place->id()->toString(), $key));
    }

    private function makeCover(ServiceProvider $place, string $key): void
    {
        $this->em->clear();
        (new MakePhotoCoverHandler($this->providers))(new MakePhotoCover($place->id()->toString(), $place->ownerId()->toString(), $key));
    }

    /** Another request: its own EntityManager over the same connection. */
    private function elsewhere(ServiceProvider $place, \Closure $act): void
    {
        $repository = new DoctrineServiceProviderRepository(new EntityManager($this->db, $this->em->getConfiguration(), $this->em->getEventManager()));
        $fresh = $repository->find($place->id());
        self::assertNotNull($fresh);
        $act($fresh);
        $repository->save($fresh);
    }

    // ---------------------------------------------------------------- order (AC-21, AC-22)

    public function testAnAddStoresTheFilesThenLoadsThenSaves(): void
    {
        $place = $this->place();

        $this->add($place);

        self::assertSame(['keep', 'find', 'save', 'saved'], $this->calls());
        $keys = $this->keysOf($place->id()->toString());
        self::assertCount(1, $keys);
        self::assertSame(self::filesFor(...$keys), self::placeFiles());
    }

    /** @return iterable<string, array{string}> */
    public static function removers(): iterable
    {
        yield 'the owner' => ['owner'];
        yield 'a moderator' => ['moderator'];
    }

    #[DataProvider('removers')]
    public function testFilesAreDiscardedOnlyAfterTheSaveHasReturned(string $who): void
    {
        $place = $this->place();
        $id = $place->id()->toString();
        [$first, $second] = $this->givePhotos($id, 2);

        $this->remove($place, $first, $who);

        self::assertSame(['find', 'save', 'saved', 'discard'], $this->calls());
        self::assertSame([$second], $this->keysOf($id));
        self::assertSame(self::filesFor($second), self::placeFiles());
    }

    #[DataProvider('removers')]
    public function testRemovingAPhotoThatHasGoneSavesAndDiscardsNothing(string $who): void
    {
        $place = $this->place();
        $id = $place->id()->toString();
        $keys = $this->givePhotos($id, 2);
        $version = $this->versionOf($id);

        $this->remove($place, self::newKey(), $who);

        self::assertSame(['find'], $this->calls());
        self::assertSame($version, $this->versionOf($id));
        self::assertSame($keys, $this->keysOf($id));
        self::assertSame(self::filesFor(...$keys), self::placeFiles());
    }

    #[DataProvider('removers')]
    public function testASaveThatFailsOnRemoveLeavesEveryFile(string $who): void
    {
        $place = $this->place();
        $id = $place->id()->toString();
        $keys = $this->givePhotos($id, 2);
        $this->saveFails = OptimisticLockException::lockFailed($place);

        try {
            $this->remove($place, $keys[0], $who);
            self::fail('Swallowed.');
        } catch (OptimisticLockException) {
        }

        self::assertSame($keys, $this->keysOf($id));
        self::assertSame(self::filesFor(...$keys), self::placeFiles());
    }

    public function testMakingACoverWritesTheOrderAndTouchesNoFile(): void
    {
        $place = $this->place();
        $id = $place->id()->toString();
        [$a, $b, $c] = $this->givePhotos($id, 3);
        $version = $this->versionOf($id);

        $this->makeCover($place, $c);

        self::assertSame([$c, $a, $b], $this->keysOf($id));
        self::assertSame($version + 1, $this->versionOf($id));
        self::assertSame(self::filesFor($a, $b, $c), self::placeFiles());
        self::assertNotContains('discard', $this->calls());

        $this->makeCover($place, $c);
        self::assertSame($version + 1, $this->versionOf($id), 'The current cover: nothing is written.');
    }

    // ---------------------------------------------------------------- AC-19, AC-22 (failures)

    /** @return iterable<string, array{\Throwable}> */
    public static function otherFailures(): iterable
    {
        yield 'the database' => [new \RuntimeException('database down')];
        // Doctrine throws this from a failed COMMIT too: it does not prove that nothing was written.
        yield 'a conflict' => [new OptimisticLockException('Commit failed', null)];
    }

    #[DataProvider('otherFailures')]
    public function testAFailedSaveOnAddKeepsTheTwoFilesForTheSweep(\Throwable $failure): void
    {
        $place = $this->place();
        $id = $place->id()->toString();
        $keys = $this->givePhotos($id, 1);
        $this->saveFails = $failure;

        try {
            $this->add($place);
            self::fail('Swallowed.');
        } catch (\Throwable $e) {
            self::assertSame($failure, $e);
        }

        self::assertSame($keys, $this->keysOf($id));
        self::assertNotContains('discard', $this->calls());
        self::assertCount(4, self::placeFiles(), 'The listed photo and exactly two orphans.');
    }

    /** @return iterable<string, array{string, class-string<\Throwable>}> */
    public static function refusals(): iterable
    {
        yield 'someone else' => ['bob', NotTheOwner::class];
        yield 'filled up while the picture was decoded' => ['full', TooManyPhotos::class];
        yield 'erased while the picture was decoded' => ['erased', ServiceProviderNotFound::class];
    }

    /** @param class-string<\Throwable> $expected */
    #[DataProvider('refusals')]
    public function testARefusedAddDiscardsItsOwnFiles(string $case, string $expected): void
    {
        $place = $this->place();
        $id = $place->id()->toString();
        $keys = $this->givePhotos($id, 9);
        $winner = self::newKey();
        $this->whileDecoding = match ($case) {
            'full' => function () use ($id, $keys, $winner): void {
                self::writeFiles($winner);
                $this->writePhotos($id, [...$keys, $winner], bump: true);
            },
            'erased' => function () use ($id): void {
                $this->db->executeStatement('DELETE FROM directory_service_provider WHERE id = ?', [$id]);
            },
            default => null,
        };

        try {
            $this->add($place, ownerId: 'bob' === $case ? '018f5b2a-0000-7000-8000-0000000000b2' : null);
            self::fail('Accepted.');
        } catch (\DomainException $e) {
            self::assertInstanceOf($expected, $e);
        }

        self::assertContains('discard', $this->calls());
        self::assertSame('full' === $case ? self::filesFor($winner, ...$keys) : self::filesFor(...$keys), self::placeFiles());
        if ('erased' !== $case) {
            self::assertCount('full' === $case ? 10 : 9, $this->keysOf($id));
        }
    }

    public function testARefusedFileNeverReachesThePlace(): void
    {
        try {
            $this->add($this->place(), 'words');
            self::fail('Accepted.');
        } catch (InvalidPhoto) {
        }

        self::assertSame(['keep'], $this->calls());
        self::assertSame([], self::placeFiles());
    }

    public function testAnUndeletableFileDoesNotFailARemovalAndLogsOneWarning(): void
    {
        $place = $this->place();
        $id = $place->id()->toString();
        [$key] = $this->givePhotos($id, 1);
        // Tests run unprivileged or as root: a non-empty directory where the file was stops both.
        $large = self::mediaDir().'/places/'.$key.'-large.webp';
        unlink($large);
        mkdir($large);
        file_put_contents($large.'/x', 'x');
        $logger = new RecordingLogger();
        $this->files = new PlacePhotoFiles(new MediaStore(self::mediaDir(), $logger), $this->db);

        $this->remove($place, $key, 'owner');

        self::assertSame([], $this->keysOf($id));
        self::assertSame(1, $logger->count());
        self::assertSame('warning', $logger->last()['level']);
        self::assertFileDoesNotExist(self::mediaDir().'/places/'.$key.'-thumb.webp');
    }

    // ---------------------------------------------------------------- AC-21 (a slow upload)

    /** @return iterable<string, array{string, string, string}> what happens meanwhile, column, its value after */
    public static function meanwhile(): iterable
    {
        yield 'the place form is saved' => ['revise', 'name', 'Renamed Meanwhile'];
        yield 'a room is added' => ['room', 'rooms', 'Booth'];
        yield 'a moderator takes the place down' => ['takeDown', 'status', 'taken_down'];
    }

    #[DataProvider('meanwhile')]
    public function testWhatHappensWhileThePictureIsDecodedSurvivesAndSoDoesThePhoto(string $what, string $column, string $value): void
    {
        $place = $this->place();
        $id = $place->id()->toString();
        $this->whileDecoding = function () use ($place, $what): void {
            $this->elsewhere($place, static function (ServiceProvider $p) use ($what): void {
                match ($what) {
                    'revise' => $p->revise($p->ownerId(), $p->kind(), ProviderName::fromString('Renamed Meanwhile'), $p->description(), $p->address(), $p->point(), $p->phone(), $p->showsPhone(), $p->telegram(), $p->showsTelegram(), $p->website(), $p->showsWebsite()),
                    'room' => $p->addRoom(OwnerId::fromString($p->ownerId()->toString()), RoomId::fromString('0193a1b2-0000-7000-8000-0000000000a1'), RoomName::fromString('Booth'), null, null, null, RoomEquipment::fromString('')),
                    default => $p->takeDown(new \DateTimeImmutable('@'.time())),
                };
            });
        };

        $this->add($place);

        self::assertCount(1, $this->keysOf($id));
        $stored = $this->db->fetchOne('SELECT '.$column.' FROM directory_service_provider WHERE id = ?', [$id]);
        self::assertIsString($stored);
        self::assertStringContainsString($value, $stored);
    }
}

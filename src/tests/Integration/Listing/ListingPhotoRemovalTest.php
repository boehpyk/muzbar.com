<?php

declare(strict_types=1);

namespace App\Tests\Integration\Listing;

use App\Application\Listing\Command\DeleteListing;
use App\Application\Listing\Handler\DeleteListingHandler;
use App\Domain\Identity\Entity\User;
use App\Domain\Identity\Port\QueuedMail;
use App\Domain\Identity\ValueObject\Email;
use App\Domain\Listing\Exception\ListingDeletionNotConfirmed;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\PhotoFiles;
use App\Domain\Listing\ValueObject\Photo;
use App\Infrastructure\Listing\Integration\ListingPersonalData;
use App\Infrastructure\Listing\Media\ListingPhotoFiles;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\ClearsMediaDir;
use App\Tests\Support\HandlesListingPhotos;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** listing-photos AC-17 (delete listing) and AC-18 (erasure: files first, ADR-0047 decision 4). */
final class ListingPhotoRemovalTest extends KernelTestCase
{
    use ClearsMediaDir;
    use HandlesListingPhotos;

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

    private function listing(User $seller, string $state): string
    {
        return self::inState(ListingFactory::new()->soldBy($seller)->inCategory(CategoryFactory::createOne()), $state)->create()->id()->toString();
    }

    #[DataProvider('states')]
    public function testDeletingAListingInAnyStatusDeletesAllItsFilesAndNoOthers(string $state): void
    {
        $doomed = $this->listing($this->ann, $state);
        $this->givePhotos($doomed, 3);
        $kept = $this->givePhotos($this->listing($this->ann, 'published'), 2);

        ($this->service(DeleteListingHandler::class))(new DeleteListing($doomed, 'Fender Precision V'));

        self::assertSame(self::filesFor(...$kept), self::listingFiles());
    }

    public function testAWrongConfirmationDeletesNoFile(): void
    {
        $id = $this->listing($this->ann, 'published');
        $keys = $this->givePhotos($id, 2);

        try {
            ($this->service(DeleteListingHandler::class))(new DeleteListing($id, 'Fender'));
            self::fail('Not refused.');
        } catch (ListingDeletionNotConfirmed) {
        }

        self::assertSame($keys, $this->keysOf($id));
        self::assertSame(self::filesFor(...$keys), self::listingFiles());
    }

    /** @return list<string> Bob's keys, after giving Ann photos in all five states */
    private function peoplesPhotos(): array
    {
        foreach (self::states() as [$state]) {
            $this->givePhotos($this->listing($this->ann, $state), 2);
        }
        $this->listing($this->ann, 'draft'); // and one with no photo

        return $this->givePhotos($this->listing($this->bob, 'published'), 2);
    }

    private function annsListings(): int
    {
        $n = $this->db->fetchOne('SELECT count(*) FROM listing_listing WHERE seller_id = ?', [$this->ann->id()->toString()]);
        self::assertIsInt($n);

        return $n;
    }

    public function testErasingAPersonDeletesHerFilesBeforeHerRowsAndNobodyElses(): void
    {
        $bobs = $this->peoplesPhotos();
        $real = $this->service(ListingPhotoFiles::class);
        $rowsSeen = [];
        $files = $this->createStub(PhotoFiles::class);
        $files->method('discard')->willReturnCallback(function (Photo ...$photos) use ($real, &$rowsSeen): void {
            $rowsSeen[] = $this->annsListings();
            $real->discard(...$photos);
        });
        $holder = new ListingPersonalData($this->db, $this->service(Categories::class), $this->service(QueuedMail::class), $files);

        $holder->eraseAllOf($this->ann->id());

        self::assertNotSame([], $rowsSeen);
        self::assertNotContains(0, $rowsSeen, 'The rows went before the files.');
        self::assertSame(0, $this->annsListings());
        self::assertSame(self::filesFor(...$bobs), self::listingFiles());
    }

    public function testAfterADatabaseFailureBehindTheFilesRunningItAgainFinishes(): void
    {
        $bobs = $this->peoplesPhotos();
        $queue = new class implements QueuedMail {
            public bool $down = true;

            public function discardNaming(Email $address): void
            {
            }

            public function discardMentioning(string ...$ids): void
            {
                if ($this->down) {
                    throw new \RuntimeException('database down');
                }
            }
        };
        $holder = new ListingPersonalData($this->db, $this->service(Categories::class), $queue, $this->service(ListingPhotoFiles::class));
        $rows = $this->annsListings();

        try {
            $holder->eraseAllOf($this->ann->id());
            self::fail('The failure was swallowed.');
        } catch (\RuntimeException $e) {
            self::assertSame('database down', $e->getMessage());
        }
        self::assertSame($rows, $this->annsListings(), 'The rows are still there to be found.');
        self::assertSame(self::filesFor(...$bobs), self::listingFiles(), 'The files went first.');

        $queue->down = false;
        $holder->eraseAllOf($this->ann->id());

        self::assertSame(0, $this->annsListings());
        self::assertSame(self::filesFor(...$bobs), self::listingFiles());
    }

    /**
     * A photo being committed must be seen by the erasure. One DAMA connection cannot race it, so this
     * checks that the read of the photos takes the row lock (plan D6).
     */
    public function testErasureReadsThePhotosUnderARowLock(): void
    {
        $this->peoplesPhotos();
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $this->service(ListingPersonalData::class)->eraseAllOf($this->ann->id());
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        $reads = array_values(array_filter($sql, static fn (string $q): bool => 1 === preg_match('/^\s*SELECT [^()]*\bphotos\b/', $q)));
        self::assertCount(1, $reads);
        self::assertStringContainsString('FOR UPDATE', $reads[0]);
    }
}

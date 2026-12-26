<?php

declare(strict_types=1);

namespace App\Tests\Integration\Listing;

use App\Application\Listing\Command\AddListingPhoto;
use App\Application\Listing\Command\DeleteListing;
use App\Application\Listing\Command\MakeListingPhotoCover;
use App\Application\Listing\Command\RemoveListingPhoto;
use App\Application\Listing\Command\RemoveListingPhotoAsModerator;
use App\Application\Listing\Handler\AddListingPhotoHandler;
use App\Application\Listing\Handler\DeleteListingHandler;
use App\Application\Listing\Handler\MakeListingPhotoCoverHandler;
use App\Application\Listing\Handler\RemoveListingPhotoAsModeratorHandler;
use App\Application\Listing\Handler\RemoveListingPhotoHandler;
use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Exception\InvalidPhoto;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\Exception\NotTheSeller;
use App\Domain\Listing\Exception\TooManyPhotos;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\Port\PhotoFiles;
use App\Domain\Listing\ValueObject\AttributeInput;
use App\Domain\Listing\ValueObject\AttributeSchema;
use App\Domain\Listing\ValueObject\CategoryStatus;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\ListingStatus;
use App\Domain\Listing\ValueObject\ListingTitle;
use App\Domain\Listing\ValueObject\Photo;
use App\Infrastructure\Listing\Media\ListingPhotoFiles;
use App\Infrastructure\Media\MediaStore;
use App\Tests\Factory\AttributeFactory;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Fixture\ObservedCategories;
use App\Tests\Fixture\ObservedListingRepository;
use App\Tests\Fixture\RecordingLogger;
use App\Tests\Support\BuildsImages;
use App\Tests\Support\ClearsMediaDir;
use App\Tests\Support\HandlesListingPhotos;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * listing-photos AC-19 … AC-22 against the real database, real GD and real files. DAMA has one
 * connection, so concurrency is interleaved: one writer loads, another commits (SQL), the first saves.
 */
final class ListingPhotoHandlersTest extends KernelTestCase
{
    use BuildsImages;
    use ClearsMediaDir;
    use HandlesListingPhotos;

    private Connection $db;
    private ObservedCategories $categories;
    private ListingRepository $listings;
    private PhotoFiles $files;

    protected function setUp(): void
    {
        $this->clearMediaDir();
        self::bootKernel();
        $this->db = $this->service(Connection::class);
        $this->categories = new ObservedCategories($this->service(Categories::class));
        $this->listings = new ObservedListingRepository($this->service(ListingRepository::class), $this->categories);
        $this->files = $this->recording($this->service(ListingPhotoFiles::class));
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

    /** `keep` and `discard` go into the same ordered log as the repository calls. */
    private function recording(PhotoFiles $inner): PhotoFiles
    {
        return new class($inner, $this->categories) implements PhotoFiles {
            public function __construct(private PhotoFiles $inner, private ObservedCategories $log)
            {
            }

            public function keep(string $uploadedFile): Photo
            {
                $this->log->record('keep');

                return $this->inner->keep($uploadedFile);
            }

            public function discard(Photo ...$photos): void
            {
                $this->log->record('discard');
                $this->inner->discard(...$photos);
            }
        };
    }

    private function listing(string $state = 'draft'): Listing
    {
        return self::inState(ListingFactory::new()->inCategory(CategoryFactory::createOne()), $state)->create();
    }

    private function add(Listing $listing, ?string $bytes = null, ?string $sellerId = null): void
    {
        (new AddListingPhotoHandler($this->listings, $this->categories, $this->files))(new AddListingPhoto(
            $listing->id()->toString(),
            $sellerId ?? $listing->sellerId()->toString(),
            self::sourceFile($bytes ?? self::plain(60, 40)),
        ));
    }

    private function remove(Listing $listing, string $key): void
    {
        (new RemoveListingPhotoHandler($this->listings, $this->categories, $this->files))(
            new RemoveListingPhoto($listing->id()->toString(), $listing->sellerId()->toString(), $key),
        );
    }

    private function removeAsModerator(string $id, string $key): void
    {
        (new RemoveListingPhotoAsModeratorHandler($this->listings, $this->categories, $this->files))(new RemoveListingPhotoAsModerator($id, $key));
    }

    private function clearIdentityMap(): void
    {
        $this->service(EntityManagerInterface::class)->clear();
    }

    // ---------------------------------------------------------------- AC-22 (order)

    public function testTheFilesAreStoredBeforeTheRowIsLockedAndTheRowIsSavedWithOneColumnWrite(): void
    {
        $listing = $this->listing();

        $this->add($listing);

        self::assertSame([['keep', false], ['getLocked', true], ['savePhotos', true]], $this->categories->calls());
        $keys = $this->keysOf($listing->id()->toString());
        self::assertCount(1, $keys);
        self::assertSame(self::filesFor(...$keys), self::listingFiles());
    }

    /** @return iterable<string, array{string}> */
    public static function removers(): iterable
    {
        yield 'the seller' => ['seller'];
        yield 'a moderator' => ['moderator'];
    }

    #[DataProvider('removers')]
    public function testAPhotosFilesAreDiscardedOnlyAfterTheTransaction(string $who): void
    {
        $listing = $this->listing('published');
        $id = $listing->id()->toString();
        [$first, $second] = $this->givePhotos($id, 2);

        'seller' === $who ? $this->remove($listing, $first) : $this->removeAsModerator($id, $first);

        self::assertSame([['getLocked', true], ['savePhotos', true], ['discard', false]], $this->categories->calls());
        self::assertSame([$second], $this->keysOf($id));
        self::assertSame(self::filesFor($second), self::listingFiles());
    }

    #[DataProvider('removers')]
    public function testRemovingAPhotoThatHasGoneWritesAndDiscardsNothing(string $who): void
    {
        $listing = $this->listing();
        $id = $listing->id()->toString();
        $keys = $this->givePhotos($id, 2);

        'seller' === $who ? $this->remove($listing, self::newKey()) : $this->removeAsModerator($id, self::newKey());

        self::assertSame([['getLocked', true]], $this->categories->calls());
        self::assertSame($keys, $this->keysOf($id));
        self::assertSame(self::filesFor(...$keys), self::listingFiles());
    }

    public function testMakingACoverChangesTheOrderAndTouchesNoFile(): void
    {
        $listing = $this->listing();
        $id = $listing->id()->toString();
        [$a, $b, $c] = $this->givePhotos($id, 3);

        (new MakeListingPhotoCoverHandler($this->listings, $this->categories))(new MakeListingPhotoCover($id, $listing->sellerId()->toString(), $c));

        self::assertSame([['getLocked', true], ['savePhotos', true]], $this->categories->calls());
        self::assertSame([$c, $a, $b], $this->keysOf($id));
        self::assertSame(self::filesFor($a, $b, $c), self::listingFiles());
    }

    public function testDeletingAListingLocksItAndDiscardsItsFilesAfterTheTransaction(): void
    {
        $listing = $this->listing();
        $this->givePhotos($listing->id()->toString(), 2);

        (new DeleteListingHandler($this->listings, $this->categories, $this->files))(new DeleteListing($listing->id()->toString(), $listing->title()->toString()));

        self::assertSame([['getLocked', true], ['remove', true], ['discard', false]], $this->categories->calls());
        self::assertSame([], self::listingFiles());
    }

    public function testAFailedSaveLeavesTheListingUnchangedAndAtMostTwoOrphans(): void
    {
        $listing = $this->listing();
        $id = $listing->id()->toString();
        $keys = $this->givePhotos($id, 1);
        $real = $this->service(ListingRepository::class);
        $failing = $this->createMock(ListingRepository::class);
        $failing->method('getLocked')->willReturnCallback($real->getLocked(...));
        $failing->expects(self::once())->method('savePhotos')->willThrowException(new \RuntimeException('database down'));
        $this->listings = $failing;

        try {
            $this->add($listing);
            self::fail('The failure was swallowed.');
        } catch (\RuntimeException $e) {
            self::assertSame('database down', $e->getMessage());
        }

        self::assertSame($keys, $this->keysOf($id));
        self::assertLessThanOrEqual(2, \count(array_diff(self::listingFiles(), self::filesFor(...$keys))));
        self::assertCount(2, array_intersect(self::listingFiles(), self::filesFor(...$keys)), 'The listed photo keeps its files.');
        // A failure that proves nothing about the commit discards nothing (ADR-0047 decision 3).
        self::assertNotContains('discard', array_column($this->categories->calls(), 0));
    }

    public function testAnUndeletableFileDoesNotFailARemovalAndLogsOneWarning(): void
    {
        $listing = $this->listing();
        $id = $listing->id()->toString();
        [$key] = $this->givePhotos($id, 1);
        // Tests run as root, so a non-empty directory stands where the file was.
        $large = self::mediaDir().'/listings/'.$key.'-large.webp';
        unlink($large);
        mkdir($large);
        file_put_contents($large.'/x', 'x');
        $logger = new RecordingLogger();
        $this->files = new ListingPhotoFiles(new MediaStore(self::mediaDir(), $logger), $this->db);

        $this->remove($listing, $key);

        self::assertSame([], $this->keysOf($id));
        self::assertSame(1, $logger->count());
        self::assertSame('warning', $logger->last()['level']);
        self::assertFileDoesNotExist(self::mediaDir().'/listings/'.$key.'-thumb.webp');
    }

    // ---------------------------------------------------------------- AC-19 (no lost photo)

    public function testAnUploadThatFindsTheListingFilledUpIsRefusedAndItsFilesAreGone(): void
    {
        $listing = $this->listing();
        $id = $listing->id()->toString();
        $keys = $this->givePhotos($id, 4);
        // Both requests passed the first check; this one holds the listing with four photos.
        $this->clearIdentityMap();
        self::assertCount(4, $this->service(ListingRepository::class)->get($listing->id())->photos()->toList());
        $winner = self::newKey();
        self::writeFiles($winner);
        $this->writeKeys($id, [...$keys, $winner]);

        try {
            $this->add($listing);
            self::fail('A sixth photo was accepted.');
        } catch (TooManyPhotos) {
        }

        self::assertSame([...$keys, $winner], $this->keysOf($id));
        self::assertSame(self::filesFor($winner, ...$keys), self::listingFiles());
    }

    public function testWithRoomForBothNeitherUploadLosesTheOther(): void
    {
        $listing = $this->listing();
        $id = $listing->id()->toString();
        $keys = $this->givePhotos($id, 3);
        $this->clearIdentityMap();
        $this->service(ListingRepository::class)->get($listing->id());
        $winner = self::newKey();
        self::writeFiles($winner);
        $this->writeKeys($id, [...$keys, $winner]);

        $this->add($listing);

        $stored = $this->keysOf($id);
        self::assertCount(5, $stored);
        self::assertSame([...$keys, $winner], \array_slice($stored, 0, 4));
        self::assertSame(self::filesFor(...$stored), self::listingFiles());
    }

    /** @return iterable<string, array{string, class-string<\Throwable>}> */
    public static function refusals(): iterable
    {
        yield 'someone else' => ['bob', NotTheSeller::class];
        yield 'deleted while the picture was processed' => ['deleted', ListingNotFound::class];
    }

    /** @param class-string<\Throwable> $expected */
    #[DataProvider('refusals')]
    public function testARefusedAddDiscardsItsOwnFilesAfterTheTransaction(string $case, string $expected): void
    {
        $listing = $this->listing();
        if ('deleted' === $case) {
            $this->clearIdentityMap();
            $this->service(ListingRepository::class)->get($listing->id());
            $this->db->executeStatement('DELETE FROM listing_listing WHERE id = ?', [$listing->id()->toString()]);
        }

        try {
            $this->add($listing, sellerId: 'bob' === $case ? '018f5b2a-0000-7000-8000-0000000000b2' : null);
            self::fail('Accepted.');
        } catch (\DomainException $e) {
            self::assertInstanceOf($expected, $e);
        }

        self::assertSame([], self::listingFiles());
        self::assertContains(['discard', false], $this->categories->calls());
    }

    public function testARefusedFileNeverReachesTheListing(): void
    {
        $listing = $this->listing();

        try {
            $this->add($listing, 'words');
            self::fail('Accepted.');
        } catch (InvalidPhoto) {
        }

        self::assertSame([['keep', false]], $this->categories->calls());
        self::assertSame([], self::listingFiles());
    }

    // ---------------------------------------------------------------- AC-20 (fresh under the lock)

    public function testGetLockedReadsAnAlreadyLoadedListingFresh(): void
    {
        $listing = $this->listing();
        $id = $listing->id();
        $repository = $this->service(ListingRepository::class);
        $this->clearIdentityMap();
        $loaded = $repository->get($id);
        $key = self::newKey();
        $this->writeKeys($id->toString(), [$key]);
        $this->db->executeStatement("UPDATE listing_listing SET title = 'Changed elsewhere' WHERE id = ?", [$id->toString()]);
        self::assertSame($loaded->title()->toString(), $repository->get($id)->title()->toString(), 'The premise: a plain read is the old copy.');

        $fresh = $this->service(Categories::class)->holdSteady(static fn (): Listing => $repository->getLocked($id));

        self::assertSame('Changed elsewhere', $fresh->title()->toString());
        self::assertSame($key, $fresh->photos()->cover()?->key());
    }

    public function testGetLockedThrowsForAListingDeletedSinceItWasLoaded(): void
    {
        $listing = $this->listing();
        $id = $listing->id();
        $repository = $this->service(ListingRepository::class);
        $this->clearIdentityMap();
        $repository->get($id);
        $this->db->executeStatement('DELETE FROM listing_listing WHERE id = ?', [$id->toString()]);

        $this->expectException(ListingNotFound::class);

        $this->service(Categories::class)->holdSteady(static fn (): Listing => $repository->getLocked($id));
    }

    public function testGetLockedThrowsForAnUnknownId(): void
    {
        $repository = $this->service(ListingRepository::class);

        $this->expectException(ListingNotFound::class);

        $this->service(Categories::class)->holdSteady(static fn (): Listing => $repository->getLocked(ListingId::fromString('018f5b2a-0000-7000-8000-00000000dead')));
    }

    // ---------------------------------------------------------------- AC-21 (other writers)

    /** @return iterable<string, array{string, \Closure(Listing, ListingRepository): void}> state, the other writer */
    public static function otherWriters(): iterable
    {
        $at = new \DateTimeImmutable(gmdate('Y-m-d\TH:i:00+00:00'));

        yield 'revise' => ['draft', static function (Listing $l, ListingRepository $r): void {
            $l->revise($l->sellerId(), $l->categoryId(), CategoryStatus::Leaf, AttributeSchema::none(), ListingTitle::fromString('Revised'), $l->description(), $l->price(), AttributeInput::fromArray([]), null);
            $r->save($l);
        }];
        yield 'publish' => ['draft', static function (Listing $l, ListingRepository $r) use ($at): void {
            $l->publish($l->sellerId(), CategoryStatus::Leaf, AttributeSchema::none(), $at);
            $r->save($l);
        }];
        yield 'renew' => ['published', static function (Listing $l, ListingRepository $r) use ($at): void {
            $l->renew($l->sellerId(), CategoryStatus::Leaf, AttributeSchema::none(), $at);
            $r->save($l);
        }];
        yield 'withdraw' => ['published', static function (Listing $l, ListingRepository $r): void {
            $l->withdraw($l->sellerId());
            $r->save($l);
        }];
        yield 'take down' => ['published', static function (Listing $l, ListingRepository $r) use ($at): void {
            $l->takeDown($at);
            self::assertTrue($r->saveModeration($l, ListingStatus::Published));
        }];
        yield 'reinstate' => ['taken_down', static function (Listing $l, ListingRepository $r): void {
            $l->reinstate();
            self::assertTrue($r->saveModeration($l, ListingStatus::TakenDown));
        }];
        yield 'reminder' => ['published', static function (Listing $l, ListingRepository $r): void {
            $expiresAt = $l->expiresAt();
            self::assertNotNull($expiresAt);
            self::assertTrue($l->remindToRenew($expiresAt->modify('-1 day')));
            self::assertTrue($r->saveRenewalReminder($l));
        }];
    }

    /** @param \Closure(Listing, ListingRepository): void $write */
    #[DataProvider('otherWriters')]
    public function testAPhotoCommittedBetweenAWritersLoadAndSaveSurvivesIt(string $state, \Closure $write): void
    {
        $id = $this->listing($state)->id();
        $repository = $this->service(ListingRepository::class);
        $this->clearIdentityMap();
        $loaded = $repository->get($id);
        $key = self::newKey();
        $this->writeKeys($id->toString(), [$key]);
        $before = $this->db->fetchAssociative('SELECT * FROM listing_listing WHERE id = ?', [$id->toString()]);

        $write($loaded, $repository);

        self::assertNotSame($before, $this->db->fetchAssociative('SELECT * FROM listing_listing WHERE id = ?', [$id->toString()]), 'The writer wrote.');
        self::assertSame([$key], $this->keysOf($id->toString()));
    }

    public function testThePhotoWriteRevertsNoColumnAndNoValueAnotherWriterCommitted(): void
    {
        $category = CategoryFactory::createOne();
        $serial = AttributeFactory::new()->inCategory($category)->coded('serial')->text()->create();
        $id = ListingFactory::new()->inCategory($category)->withValues([$serial->id()->toString() => 'SN-1'])->create()->id();
        $repository = $this->service(ListingRepository::class);
        $this->clearIdentityMap();

        $this->service(Categories::class)->holdSteady(function () use ($id, $repository): void {
            $stale = $repository->getLocked($id);
            $this->db->executeStatement("UPDATE listing_listing SET title = 'Theirs', description = 'Theirs', price_amount = 42, status = 'published', published_at = now()::timestamptz(0), expires_at = now()::timestamptz(0), taken_down_at = now()::timestamptz(0), renewal_reminded_for = now()::timestamptz(0), location_latitude = 1, location_longitude = 2 WHERE id = ?", [$id->toString()]);
            $this->db->executeStatement("UPDATE listing_attribute_value SET value_text = 'SN-2' WHERE listing_id = ?", [$id->toString()]);
            $before = $this->withoutPhotos($id->toString());
            $values = $this->db->fetchAllAssociative('SELECT * FROM listing_attribute_value WHERE listing_id = ?', [$id->toString()]);

            $stale->addPhoto($stale->sellerId(), Photo::of(str_repeat('a', 32), 10, 10));
            $repository->savePhotos($stale);

            self::assertSame($before, $this->withoutPhotos($id->toString()));
            self::assertSame($values, $this->db->fetchAllAssociative('SELECT * FROM listing_attribute_value WHERE listing_id = ?', [$id->toString()]));
        });

        self::assertSame([str_repeat('a', 32)], $this->keysOf($id->toString()));
    }

    /** @return array<string, mixed> */
    private function withoutPhotos(string $id): array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM listing_listing WHERE id = ?', [$id]);
        self::assertIsArray($row);
        unset($row['photos']);

        return $row;
    }

    // ---------------------------------------------------------------- failure contract: a malformed row

    /** @return iterable<string, array{string}> */
    public static function malformedRows(): iterable
    {
        $photo = '{"key": "'.str_repeat('a', 32).'", "width": 1, "height": 1}';
        yield 'not a list' => ['{"a": 1}'];
        yield 'no key' => ['[{"width": 1, "height": 1}]'];
        yield 'a bad key' => ['[{"key": "../x", "width": 1, "height": 1}]'];
        yield 'a string width' => ['[{"key": "'.str_repeat('a', 32).'", "width": "1", "height": 1}]'];
        yield 'twice one key' => ['['.$photo.', '.$photo.']'];
    }

    #[DataProvider('malformedRows')]
    public function testAMalformedRowRefusesToLoad(string $json): void
    {
        $id = $this->listing()->id();
        $this->db->executeStatement('UPDATE listing_listing SET photos = ? WHERE id = ?', [$json, $id->toString()]);
        $this->clearIdentityMap();

        try {
            $this->service(ListingRepository::class)->get($id);
            self::fail('A malformed row loaded.');
        } catch (\Doctrine\DBAL\Types\Exception\ValueNotConvertible $e) {
            self::assertStringContainsString('listing_photos', $e->getMessage());
        }
    }
}

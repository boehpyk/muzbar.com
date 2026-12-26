<?php

declare(strict_types=1);

namespace App\Tests\Integration\Listing;

use App\Application\Catalog\Command\DeleteAttribute;
use App\Application\Catalog\Command\DeleteCategory;
use App\Application\Catalog\Handler\DeleteAttributeHandler;
use App\Application\Catalog\Handler\DeleteCategoryHandler;
use App\Application\Listing\Command\DeleteListing;
use App\Application\Listing\Handler\DeleteListingHandler;
use App\Application\Notification\Command\MatchSearchAlerts;
use App\Domain\Catalog\Entity\Attribute;
use App\Domain\Catalog\Entity\Category;
use App\Domain\Identity\Entity\User;
use App\Domain\Identity\ValueObject\Email;
use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Exception\ListingDeletionNotConfirmed;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\Port\PhotoFiles;
use App\Tests\Factory\AttributeFactory;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\Fixture\ObservedCategories;
use App\Tests\Fixture\ObservedListingRepository;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\QueuesEnquiryMail;
use App\Tests\Support\QueuesRealMail;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** admin-delete-listing AC-1, AC-2, AC-3, AC-5, AC-8, AC-9, AC-10, against the real database and queues. */
final class DeleteListingTest extends KernelTestCase
{
    use QueuesEnquiryMail;
    use QueuesRealMail;

    /**
     * Tables with a `listing_id` that `remove()` leaves alone. Only this one: "this member was already
     * told about that listing" (ADR-0044 accepts such leftovers).
     */
    private const array KEPT = ['notification_alert_notice'];

    private Connection $db;
    private User $seller;
    private Category $category;
    private Attribute $leftHanded;
    private int $buyers = 0;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = $this->service(Connection::class);
        $this->seller = UserFactory::createOne(['email' => Email::fromString('ann@example.com')]);
        $this->category = CategoryFactory::createOne();
        $this->leftHanded = AttributeFactory::new()->inCategory($this->category)->coded('left-handed')->boolean()->create();
    }

    /** @return iterable<string, array{string}> */
    public static function states(): iterable
    {
        foreach (['draft', 'published', 'expired', 'withdrawn', 'taken_down'] as $state) {
            yield $state => [$state];
        }
    }

    #[DataProvider('states')]
    public function testAListingOfAnyStatusGoesWithEverythingAboutItAndNothingElse(string $state): void
    {
        $doomed = $this->listing($state);
        $twin = $this->listing('published'); // same seller, same title
        foreach ([$doomed, $twin] as $listing) {
            $this->giveItEverything($listing);
        }
        $before = $this->rowsAbout($doomed);
        self::assertNotContains(0, $before, 'The fixture lacks a row somewhere, so this proves nothing. A new table with a listing_id? See DoctrineListingRepository::remove().');
        $twins = $this->rowsAbout($twin);
        $messages = $this->db->fetchOne('SELECT count(*) FROM messenger_messages');

        $this->delete($doomed);

        self::assertSame(array_fill_keys(array_keys($before), 0), $this->rowsAbout($doomed));
        self::assertSame($twins, $this->rowsAbout($twin));
        // Counted without looking for the id: a mail that stopped naming its listing would be left behind here.
        // Per queue: an alert mail and a matching message, and for a live listing the enquiry and the answer too.
        self::assertSame(2 * (('published' === $state ? 4 : 2) + 4), $messages);
        self::assertSame(2 * 4, $this->db->fetchOne('SELECT count(*) FROM messenger_messages'));
        self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM identity_user WHERE id = ?', [$this->seller->id()->toString()]));
    }

    /** @return iterable<string, array{string}> */
    public static function wrongTitles(): iterable
    {
        yield 'blank' => [''];
        yield 'only spaces' => ['  '];
        yield 'another title' => ['Fender'];
        yield 'other case' => ['fender  jazz bass'];
        yield 'no space' => ['FenderJazz Bass'];
        yield 'invalid UTF-8' => ["Fender  Jazz Bass\xC3"];
    }

    #[DataProvider('wrongTitles')]
    public function testAWrongTitleDeletesNothing(string $typed): void
    {
        $listing = $this->listing('published', 'Fender  Jazz Bass');
        $this->giveItEverything($listing);
        $before = $this->rowsAbout($listing);

        try {
            $this->delete($listing, $typed);
            self::fail('It was not refused.');
        } catch (ListingDeletionNotConfirmed) {
        }

        self::assertSame($before, $this->rowsAbout($listing));
    }

    /** L-3 allows a title nobody can see. A blank confirmation must not match it; the title itself still does. */
    public function testABlankConfirmationNeverMatchesAnInvisibleTitle(): void
    {
        $listing = $this->listing('draft', "\u{A0}\u{A0}\u{A0}");

        foreach (['', ' '] as $blank) {
            try {
                $this->delete($listing, $blank);
                self::fail('It was not refused.');
            } catch (ListingDeletionNotConfirmed) {
            }
        }
        self::assertSame(1, $this->rowsAbout($listing)['listing_listing']);

        $this->delete($listing);
        self::assertSame(0, $this->rowsAbout($listing)['listing_listing']);
    }

    /** The stored title has two spaces; a browser shows, and copies, one. */
    public function testRunsOfSpacesDoNotMatter(): void
    {
        foreach (['Fender Jazz Bass', "  Fender  Jazz\tBass "] as $typed) {
            $listing = $this->listing('draft', 'Fender  Jazz Bass');

            $this->delete($listing, $typed);

            self::assertSame(0, $this->rowsAbout($listing)['listing_listing'], $typed);
        }
    }

    public function testASecondDeleteFindsNothing(): void
    {
        $listing = $this->listing('draft');
        $this->delete($listing);

        $this->expectException(ListingNotFound::class);
        $this->delete($listing);
    }

    /** AC-8: the seller's request loaded the listing, an admin deleted it, then the seller's write arrives. */
    public function testASaveAfterTheDeleteIsRefusedAndLeavesNoValues(): void
    {
        $loaded = $this->listing('published');
        foreach (['listing_attribute_value' => 'listing_id', 'listing_listing' => 'id'] as $table => $column) {
            $this->db->executeStatement(\sprintf('DELETE FROM %s WHERE %s = ?', $table, $column), [$loaded->id()->toString()]);
        }

        try {
            $this->service(ListingRepository::class)->save($loaded);
            self::fail('It was not refused.');
        } catch (ListingNotFound) {
        }

        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM listing_attribute_value WHERE listing_id = ?', [$loaded->id()->toString()]));
    }

    /** AC-8: a save in progress holds the row lock, so the delete must wait for it before it deletes anything. */
    public function testTheRowIsLockedBeforeTheFirstDelete(): void
    {
        $listing = $this->listing('published');
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);
        QueryRecordingStatement::install($pdo);
        try {
            $this->delete($listing);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        $order = array_values(array_filter(array_map(static fn (string $statement): string => match (true) {
            str_contains($statement, 'FOR UPDATE') => 'lock',
            1 === preg_match('/^\s*DELETE FROM (\w+)/', $statement, $m) => $m[1],
            default => '',
        }, $sql)));

        self::assertSame('lock', $order[0]);
        self::assertSame('listing_listing', $order[\count($order) - 1]);
    }

    public function testEverythingHappensInsideHoldSteady(): void
    {
        $categories = new ObservedCategories($this->service(Categories::class));
        $handler = new DeleteListingHandler(new ObservedListingRepository($this->service(ListingRepository::class), $categories), $categories, $this->service(PhotoFiles::class));
        $listing = $this->listing('draft');

        $handler(new DeleteListing($listing->id()->toString(), $listing->title()->toString()));

        self::assertSame([['getLocked', true], ['remove', true]], $categories->calls());
    }

    /** AC-9: `holdSteady()` is one transaction, so a failure after the last delete takes them all back. */
    public function testAFailureLeavesEverythingInPlace(): void
    {
        $listing = $this->listing('published');
        $this->giveItEverything($listing);
        $before = $this->rowsAbout($listing);

        try {
            $this->service(Categories::class)->holdSteady(function () use ($listing): void {
                $this->service(ListingRepository::class)->remove($listing);
                self::assertSame(0, $this->rowsAbout($listing)['listing_listing']);
                throw new \RuntimeException('down');
            });
        } catch (\RuntimeException $e) {
            self::assertSame('down', $e->getMessage());
        }

        self::assertSame($before, $this->rowsAbout($listing));
    }

    /** AC-10: the reason this feature exists. */
    public function testTheCategoryAndTheAttributeItUsedCanBeDeletedAfterwards(): void
    {
        $listing = $this->listing('draft');
        $this->delete($listing);
        $this->service(EntityManagerInterface::class)->clear();

        ($this->service(DeleteAttributeHandler::class))(new DeleteAttribute($this->leftHanded->id()->toString()));
        ($this->service(DeleteCategoryHandler::class))(new DeleteCategory($this->category->id()->toString()));

        self::assertSame(0, $this->db->fetchOne('SELECT count(*) FROM catalog_category'));
    }

    // ---------------------------------------------------------------- helpers

    private function listing(string $state, string $title = 'Test'): Listing
    {
        $factory = ListingFactory::new()->soldBy($this->seller)->inCategory($this->category)->titled($title)
            ->withValues([$this->leftHanded->id()->toString() => 'yes']);

        return (match ($state) {
            'draft' => $factory,
            'published' => $factory->published(),
            'expired' => $factory->published(ListingFactory::defaultPublishedAt()->modify('-40 days')),
            'withdrawn' => $factory->withdrawn(),
            'taken_down' => $factory->takenDown(),
            default => throw new \LogicException($state),
        })->create();
    }

    /** An enquiry with both its mails, an alert mail and an alert-matching message, each queued and failed. */
    private function giveItEverything(Listing $listing): void
    {
        $buyer = UserFactory::createOne(['email' => Email::fromString(\sprintf('buyer%d@example.com', ++$this->buyers))]);
        $id = $listing->id()->toString();
        // An enquiry can only be sent to a live listing, so for the others the row and mail are written directly.
        if ($listing->isLiveAt(new \DateTimeImmutable('@'.time()))) {
            $this->enquire($listing, $buyer);
        } else {
            $this->db->insert('listing_enquiry', ['id' => $buyer->id()->toString(), 'listing_id' => $id, 'seller_id' => $this->seller->id()->toString(), 'buyer_id' => $buyer->id()->toString(), 'sent_at' => '2026-12-01 10:00:00+00']);
        }
        foreach (['async', 'failed'] as $transport) {
            $this->queue($this->mailTo('subscriber@example.com')->text('View the listing: https://muzbar.com/listings/'.$id), $transport);
            $this->queueMessage(new MatchSearchAlerts($id, $this->seller->id()->toString()), $transport);
        }
    }

    /** @return array<string, int> rows per table; the tables are discovered, so a new one is seen */
    private function rowsAbout(Listing $listing): array
    {
        /** @var list<string> $tables */
        $tables = $this->db->fetchFirstColumn("SELECT table_name FROM information_schema.columns WHERE table_schema = 'public' AND column_name = 'listing_id' ORDER BY 1");
        $id = $listing->id()->toString();
        $counts = [];
        foreach (array_diff($tables, self::KEPT) as $table) {
            $counts[$table] = $this->countRows(\sprintf('SELECT count(*) FROM %s WHERE listing_id = ?', $table), $id);
        }
        self::assertArrayHasKey('search_listing_text', $counts, 'The discovery found nothing.');
        $counts['listing_listing'] = $this->countRows('SELECT count(*) FROM listing_listing WHERE id = ?', $id);
        foreach (['default', 'failed'] as $queue) {
            $counts['messages in '.$queue] = $this->countRows("SELECT count(*) FROM messenger_messages WHERE queue_name = '$queue' AND strpos(body, ?) > 0", $id);
        }

        return $counts;
    }

    private function countRows(string $sql, string $id): int
    {
        $count = $this->db->fetchOne($sql, [$id]);
        self::assertIsInt($count);

        return $count;
    }

    private function delete(Listing $listing, ?string $typed = null): void
    {
        ($this->service(DeleteListingHandler::class))(new DeleteListing($listing->id()->toString(), $typed ?? $listing->title()->toString()));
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
}

<?php

declare(strict_types=1);

namespace App\Tests\Integration\Listing;

use App\Application\Catalog\Command\ArchiveAttributeOption;
use App\Application\Catalog\Command\DefineAttribute;
use App\Application\Catalog\Handler\ArchiveAttributeOptionHandler;
use App\Application\Catalog\Handler\DefineAttributeHandler;
use App\Application\Listing\Command\DraftListing;
use App\Application\Listing\Command\RenewListing;
use App\Application\Listing\Command\ReviseListing;
use App\Application\Listing\Command\WithdrawListing;
use App\Application\Listing\Handler\DraftListingHandler;
use App\Application\Listing\Handler\RenewListingHandler;
use App\Application\Listing\Handler\ReviseListingHandler;
use App\Application\Listing\Handler\WithdrawListingHandler;
use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Exception\InvalidAttributeValue;
use App\Domain\Listing\Exception\ListingIncomplete;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\Exception\ListingNotPublished;
use App\Domain\Listing\Exception\NotTheSeller;
use App\Domain\Listing\Exception\UnknownCategory;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\ListingStatus;
use App\Domain\Listing\ValueObject\SellerId;
use App\Domain\Shared\Port\DomainEventDispatcher;
use App\Tests\Factory\ListingFactory;
use App\Tests\Fixture\FrozenClock;
use App\Tests\Fixture\SpyDomainEventDispatcher;
use App\Tests\Support\BuildsTheValuesTree;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * listing-expiry AC-7 (the renew handler) and AC-8 (every publish path sets `expires_at`) against the
 * real `muzbar_test` database (DAMA rollback). The Clock is frozen at `t` = yesterday 10:00:00 UTC
 * (`ListingFactory::yesterdayAt()`); a listing "published at t" is therefore live, and one published
 * 40 days before `t` is expired. That the handler runs inside `holdSteady()` is
 * `CategoryTreeLockTest`'s case; this file is about what it writes.
 */
final class ListingRenewHandlerTest extends KernelTestCase
{
    use BuildsTheValuesTree;

    private const int DAY = 86400;

    private Connection $db;
    private EntityManagerInterface $em;
    private string $ann;
    private string $bob;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = $this->service(Connection::class);
        $this->em = $this->service(EntityManagerInterface::class);
        $this->buildTheValuesTree();
        $this->ann = Uuid::v7()->toRfc4122();
        $this->bob = Uuid::v7()->toRfc4122();
    }

    private static function t(): \DateTimeImmutable
    {
        return ListingFactory::yesterdayAt('10:00:00');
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

    private function renewer(?\DateTimeImmutable $now = null): RenewListingHandler
    {
        return new RenewListingHandler($this->service(ListingRepository::class), $this->service(Categories::class), new FrozenClock($now ?? self::t()));
    }

    /**
     * @return array<string, string> complete: condition = Used, brand = Fender
     */
    private function details(): array
    {
        return [
            $this->condition->id()->toString() => $this->optionIdOf($this->condition, 'Used'),
            $this->brand->id()->toString() => $this->optionIdOf($this->brand, 'Fender'),
        ];
    }

    private function publishedAt(\DateTimeImmutable $at): ListingId
    {
        return ListingFactory::new()->inCategory($this->electric)->soldBy(SellerId::fromString($this->ann))->withValues($this->details())->published($at)->create()->id();
    }

    private function fresh(ListingId $id): Listing
    {
        $this->em->clear();

        return $this->service(ListingRepository::class)->get($id);
    }

    private function epoch(ListingId $id, string $column): ?int
    {
        $value = $this->db->fetchOne(\sprintf('SELECT extract(epoch FROM %s)::bigint FROM listing_listing WHERE id = ?', $column), [$id->toString()]);

        return \is_int($value) || \is_string($value) ? (int) $value : null;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return $this->db->fetchAllAssociative('SELECT * FROM listing_listing ORDER BY id');
    }

    // ---------------------------------------------------------------- AC-7

    public function testRenewingAnExpiredListingSetsExpiryToThirtyDaysAfterTheClockAndKeepsPublishedAt(): void
    {
        $at = self::t()->modify('-40 days');
        $id = $this->publishedAt($at);
        self::assertSame($at->getTimestamp() + 30 * self::DAY, $this->epoch($id, 'expires_at'), 'The fixture is not expired, so the renew below proves little.');

        ($this->renewer())(new RenewListing($id->toString(), $this->ann));

        self::assertSame(self::t()->getTimestamp() + 30 * self::DAY, $this->epoch($id, 'expires_at'));
        self::assertSame($at->getTimestamp(), $this->epoch($id, 'published_at'));
        $listing = $this->fresh($id);
        self::assertSame(ListingStatus::Published, $listing->status());
        self::assertTrue($listing->isLiveAt(self::t()));
    }

    public function testRenewingEarlyExtendsFromTheClockNotFromTheCurrentExpiry(): void
    {
        $id = $this->publishedAt(self::t()->modify('-5 days'));

        ($this->renewer())(new RenewListing($id->toString(), $this->ann));

        self::assertSame(self::t()->getTimestamp() + 30 * self::DAY, $this->epoch($id, 'expires_at'));
    }

    public function testTheRenewHandlerHasNoEventDispatcherSoItCanDispatchNothing(): void
    {
        $types = array_map(
            static fn (\ReflectionParameter $p): string => (string) $p->getType(),
            (new \ReflectionMethod(RenewListingHandler::class, '__construct'))->getParameters(),
        );

        self::assertNotContains(DomainEventDispatcher::class, $types, 'A renew records no event (plan D8): nothing to dispatch, so nothing to inject.');
    }

    public function testAMalformedOrUnknownIdIsListingNotFound(): void
    {
        foreach (['not-a-uuid', Uuid::v7()->toRfc4122()] as $id) {
            try {
                ($this->renewer())(new RenewListing($id, $this->ann));
                self::fail('Expected ListingNotFound for '.$id);
            } catch (ListingNotFound) {
                self::addToAssertionCount(1);
            }
        }
    }

    public function testAnotherSellerIsRefusedAndNothingIsWritten(): void
    {
        $id = $this->publishedAt(self::t()->modify('-40 days'));
        $before = $this->rows();

        $this->expectException(NotTheSeller::class);

        try {
            ($this->renewer())(new RenewListing($id->toString(), $this->bob));
        } finally {
            self::assertSame($before, $this->rows());
        }
    }

    public function testADraftAndAWithdrawnListingAreRefusedAndNothingIsWritten(): void
    {
        $draft = ListingFactory::new()->inCategory($this->electric)->soldBy(SellerId::fromString($this->ann))->create()->id();
        $withdrawn = ListingFactory::new()->inCategory($this->electric)->soldBy(SellerId::fromString($this->ann))->withValues($this->details())->withdrawn(self::t()->modify('-1 day'))->create()->id();
        $before = $this->rows();

        foreach ([$draft, $withdrawn] as $id) {
            try {
                ($this->renewer())(new RenewListing($id->toString(), $this->ann));
                self::fail('Expected ListingNotPublished.');
            } catch (ListingNotPublished) {
                self::assertSame($before, $this->rows());
            }
        }
    }

    public function testAListingOnAMissingCategoryIsRefusedAndNothingIsWritten(): void
    {
        $id = ListingFactory::new()->soldBy(SellerId::fromString($this->ann))->published(self::t()->modify('-40 days'))->create()->id();
        $before = $this->rows();

        try {
            ($this->renewer())(new RenewListing($id->toString(), $this->ann));
            self::fail('Expected UnknownCategory.');
        } catch (UnknownCategory) {
            self::assertSame($before, $this->rows());
        }
    }

    public function testRenewIsRefusedWhenTheSchemaGainedARequiredAttributeSinceThePublish(): void
    {
        $id = $this->publishedAt(self::t()->modify('-40 days'));
        ($this->service(DefineAttributeHandler::class))(new DefineAttribute($this->instruments->id()->toString(), 'text', 'Colour', 'colour', true));
        $before = $this->rows();

        try {
            ($this->renewer())(new RenewListing($id->toString(), $this->ann));
            self::fail('Expected ListingIncomplete.');
        } catch (ListingIncomplete) {
            self::assertSame($before, $this->rows());
        }
    }

    public function testRenewIsRefusedWhenAStoredOptionHasSinceBeenArchived(): void
    {
        $id = $this->publishedAt(self::t()->modify('-40 days'));
        ($this->service(ArchiveAttributeOptionHandler::class))(new ArchiveAttributeOption($this->brand->id()->toString(), $this->optionIdOf($this->brand, 'Fender')));
        $before = $this->rows();

        try {
            ($this->renewer())(new RenewListing($id->toString(), $this->ann));
            self::fail('Expected InvalidAttributeValue.');
        } catch (InvalidAttributeValue) {
            self::assertSame($before, $this->rows());
        }
    }

    // ---------------------------------------------------------------- AC-8

    private function drafter(\DateTimeImmutable $now): DraftListingHandler
    {
        return new DraftListingHandler($this->service(ListingRepository::class), $this->service(Categories::class), new FrozenClock($now), new SpyDomainEventDispatcher());
    }

    private function reviser(\DateTimeImmutable $now): ReviseListingHandler
    {
        return new ReviseListingHandler($this->service(ListingRepository::class), $this->service(Categories::class), new FrozenClock($now), new SpyDomainEventDispatcher());
    }

    private function revision(ListingId $id, bool $publish): ReviseListing
    {
        return new ReviseListing($id->toString(), $this->ann, $this->electric->id()->toString(), 'Title', 'Desc', '1234.50', 'EUR', $this->details(), $publish, '', '');
    }

    public function testDraftAndPublishStoresExpiryThirtyDaysAfterTheClock(): void
    {
        $id = ($this->drafter(self::t()))(new DraftListing($this->ann, $this->electric->id()->toString(), 'Fender Precision V', 'Desc', '1234.50', 'EUR', $this->details(), true, '', ''));

        self::assertSame(self::t()->getTimestamp() + 30 * self::DAY, $this->epoch($id, 'expires_at'));
        self::assertSame(self::t()->getTimestamp(), $this->epoch($id, 'published_at'));
    }

    public function testADraftedButNotPublishedListingHasNoExpiry(): void
    {
        $id = ($this->drafter(self::t()))(new DraftListing($this->ann, $this->electric->id()->toString(), 'Fender Precision V', 'Desc', '1234.50', 'EUR', $this->details(), false, '', ''));

        self::assertNull($this->epoch($id, 'expires_at'));
    }

    public function testReviseAndPublishOnADraftStoresExpiryThirtyDaysAfterTheClock(): void
    {
        $id = ListingFactory::new()->inCategory($this->electric)->soldBy(SellerId::fromString($this->ann))->create()->id();

        ($this->reviser(self::t()))($this->revision($id, true));

        self::assertSame(self::t()->getTimestamp() + 30 * self::DAY, $this->epoch($id, 'expires_at'));
    }

    public function testPublishingAgainAfterAWithdrawStoresAFreshExpiryFromTheNewClock(): void
    {
        $id = ListingFactory::new()->inCategory($this->electric)->soldBy(SellerId::fromString($this->ann))->create()->id();
        ($this->reviser(self::t()))($this->revision($id, true));
        ($this->service(WithdrawListingHandler::class))(new WithdrawListing($id->toString(), $this->ann));
        self::assertSame(self::t()->getTimestamp() + 30 * self::DAY, $this->epoch($id, 'expires_at'), 'A withdraw keeps the stored expiry.');
        $t2 = self::t()->modify('+3 days 2 hours');

        ($this->reviser($t2))($this->revision($id, true));

        self::assertSame($t2->getTimestamp() + 30 * self::DAY, $this->epoch($id, 'expires_at'));
        self::assertSame($t2->getTimestamp(), $this->epoch($id, 'published_at'));
    }
}

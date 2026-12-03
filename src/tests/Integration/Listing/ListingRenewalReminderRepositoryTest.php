<?php

declare(strict_types=1);

namespace App\Tests\Integration\Listing;

use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\SellerId;
use App\Tests\Factory\ListingFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\BuildsTheValuesTree;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Uid\Uuid;

/**
 * listing-renewal-reminder AC-4 (the selection, the fourth copy of "live") and AC-5 (the claim)
 * against the real `muzbar_test` database. The selection's rows are raw-inserted with explicit
 * `expires_at` / `renewal_reminded_for` so every boundary is exact; the claim's listing goes through
 * the factory, values included, so "nothing else changed" has something to protect.
 */
final class ListingRenewalReminderRepositoryTest extends KernelTestCase
{
    use BuildsTheValuesTree;

    private Connection $db;
    private EntityManagerInterface $em;
    private ListingRepository $listings;

    protected function setUp(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        $em = self::getContainer()->get(EntityManagerInterface::class);
        $listings = self::getContainer()->get(ListingRepository::class);
        self::assertInstanceOf(Connection::class, $db);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        self::assertInstanceOf(ListingRepository::class, $listings);
        [$this->db, $this->em, $this->listings] = [$db, $em, $listings];
    }

    private static function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-02 10:00:00', new \DateTimeZone('UTC'));
    }

    private function insert(string $suffix, string $status, ?\DateTimeImmutable $expiresAt, ?\DateTimeImmutable $remindedFor = null): string
    {
        $id = '018f5b2a-0000-7000-8000-0000000000'.$suffix;
        $this->db->executeStatement(
            "INSERT INTO listing_listing (id, seller_id, category_id, title, description, price_amount, price_currency, status, published_at, expires_at, renewal_reminded_for)
             VALUES (?, '018f5b2a-0000-7000-8000-0000000000a1', '018f5b2a-0000-7000-8000-0000000000e1', 'Row', '', 100, 'EUR', ?, ?, ?, ?)",
            [$id, $status, 'draft' === $status ? null : '2026-11-01 00:00:00+00', $expiresAt?->format('Y-m-d H:i:sP'), $remindedFor?->format('Y-m-d H:i:sP')],
        );

        return $id;
    }

    /**
     * @param list<ListingId> $ids
     *
     * @return list<string>
     */
    private static function strings(array $ids): array
    {
        return array_map(static fn (ListingId $id): string => $id->toString(), $ids);
    }

    // ---------------------------------------------------------------- AC-4

    /**
     * @return array{list<string>, \DateTimeImmutable, \DateTimeImmutable} the ids expected, in order
     */
    private function selectionFixture(): array
    {
        $now = self::now();
        $dueBy = Listing::renewalReminderDueBy($now);

        $atDueBy = $this->insert('01', 'published', $dueBy);
        $this->insert('02', 'published', $dueBy->modify('+1 second'));
        $atNow = $this->insert('03', 'published', $now);
        $this->insert('04', 'published', $now->modify('-1 second'));
        $this->insert('05', 'draft', $now->modify('+1 day'));
        $this->insert('06', 'withdrawn', $now->modify('+1 day'));
        $this->insert('07', 'published', $now->modify('+1 day'), $now->modify('+1 day'));
        $earlier = $this->insert('09', 'published', $now->modify('+1 day'), $now->modify('-29 days'));
        $tied = $this->insert('08', 'published', $now->modify('+1 day'));

        // Ordered by expires_at, then id: `08` sorts before `09` although both expire together.
        return [[$atNow, $tied, $earlier, $atDueBy], $now, $dueBy];
    }

    public function testTheSelectionReturnsExactlyTheLiveUnremindedRowsInsideTheWindowOrderedByExpiryThenId(): void
    {
        [$expected, $now, $dueBy] = $this->selectionFixture();

        self::assertSame($expected, self::strings($this->listings->dueForRenewalReminder($now, $dueBy, 100)));
    }

    public function testTheLimitCapsTheSelectionAtTheEarliestRows(): void
    {
        [$expected, $now, $dueBy] = $this->selectionFixture();

        self::assertSame(\array_slice($expected, 0, 2), self::strings($this->listings->dueForRenewalReminder($now, $dueBy, 2)));
    }

    public function testTheCountIsTheSizeOfTheUnlimitedSelection(): void
    {
        [$expected, $now, $dueBy] = $this->selectionFixture();

        self::assertSame(\count($expected), $this->listings->countDueForRenewalReminder($now, $dueBy));
        self::assertSame(4, $this->listings->countDueForRenewalReminder($now, $dueBy));
    }

    public function testARowWithoutAnExpiryIsNeverSelected(): void
    {
        $this->insert('0a', 'published', null);

        self::assertSame([], $this->listings->dueForRenewalReminder(self::now(), Listing::renewalReminderDueBy(self::now()), 100));
    }

    // ---------------------------------------------------------------- AC-5

    /** A published listing with stored values, expiring exactly three days after `now()`. */
    private function publishedWithValues(): Listing
    {
        $this->buildTheValuesTree();
        $at = self::now()->modify('+3 days -30 days');

        return ListingFactory::new()->inCategory($this->electric)->soldBy(SellerId::fromString(Uuid::v7()->toRfc4122()))->withValues([
            $this->condition->id()->toString() => $this->optionIdOf($this->condition, 'Used'),
            $this->brand->id()->toString() => $this->optionIdOf($this->brand, 'Fender'),
            $this->serial->id()->toString() => 'SN-1',
        ])->published($at)->create();
    }

    /** A freshly hydrated copy, so the claim works on what a run would have loaded. */
    private function loaded(Listing $listing): Listing
    {
        $this->em->clear();

        return $this->listings->get($listing->id());
    }

    /**
     * @return array<string, mixed>
     */
    private function row(Listing $listing): array
    {
        $row = $this->db->fetchAssociative('SELECT * FROM listing_listing WHERE id = ?', [$listing->id()->toString()]);
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function values(Listing $listing): array
    {
        return $this->db->fetchAllAssociative('SELECT * FROM listing_attribute_value WHERE listing_id = ? ORDER BY attribute_id', [$listing->id()->toString()]);
    }

    public function testTheClaimWritesOnlyTheMarkAndLeavesEveryOtherColumnAndEveryValueRowAlone(): void
    {
        $listing = $this->loaded($this->publishedWithValues());
        $rowBefore = $this->row($listing);
        $valuesBefore = $this->values($listing);
        self::assertCount(3, $valuesBefore, 'Control: the fixture has stored values to protect.');
        self::assertTrue($listing->remindToRenew(self::now()));
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $claimed = $this->listings->saveRenewalReminder($listing);
        } finally {
            $statements = QueryRecordingStatement::uninstall($pdo);
        }

        self::assertTrue($claimed);
        $rowAfter = $this->row($listing);
        self::assertNull($rowBefore['renewal_reminded_for']);
        self::assertNotNull($rowAfter['renewal_reminded_for']);
        self::assertSame($rowAfter['expires_at'], $rowAfter['renewal_reminded_for']);
        unset($rowBefore['renewal_reminded_for'], $rowAfter['renewal_reminded_for']);
        self::assertSame($rowBefore, $rowAfter, 'Another column changed.');
        self::assertSame($valuesBefore, $this->values($listing));
        self::assertNotSame([], $statements, 'Control: the recorder saw the claim.');
        foreach ($statements as $sql) {
            self::assertStringNotContainsString('listing_attribute_value', $sql);
        }
    }

    public function testTheClaimDetachesTheListingSoALaterFlushWritesNothing(): void
    {
        $listing = $this->loaded($this->publishedWithValues());
        $listing->remindToRenew(self::now());
        $this->listings->saveRenewalReminder($listing);
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        self::assertFalse($this->em->contains($listing));
        QueryRecordingStatement::install($pdo);
        try {
            $this->em->flush();
        } finally {
            $statements = QueryRecordingStatement::uninstall($pdo);
        }

        foreach ($statements as $sql) {
            self::assertStringNotContainsString('UPDATE', $sql);
        }
    }

    public function testTheClaimRefusesAndWritesNothingWhenTheListingWasRenewedSinceItWasLoaded(): void
    {
        $listing = $this->loaded($this->publishedWithValues());
        self::assertTrue($listing->remindToRenew(self::now()));
        $this->db->executeStatement("UPDATE listing_listing SET expires_at = expires_at + interval '30 days' WHERE id = ?", [$listing->id()->toString()]);
        $before = $this->row($listing);

        self::assertFalse($this->listings->saveRenewalReminder($listing));
        self::assertSame($before, $this->row($listing));
        self::assertNull($before['renewal_reminded_for']);
        self::assertFalse($this->em->contains($listing), 'A refused claim detaches too.');
    }

    public function testTheClaimRefusesAndWritesNothingWhenTheListingWasWithdrawnSinceItWasLoaded(): void
    {
        $listing = $this->loaded($this->publishedWithValues());
        self::assertTrue($listing->remindToRenew(self::now()));
        $this->db->executeStatement("UPDATE listing_listing SET status = 'withdrawn' WHERE id = ?", [$listing->id()->toString()]);
        $before = $this->row($listing);

        self::assertFalse($this->listings->saveRenewalReminder($listing));
        self::assertSame($before, $this->row($listing));
        self::assertNull($before['renewal_reminded_for']);
    }

    public function testOfTwoRunsClaimingTheSamePeriodExactlyOneWins(): void
    {
        $first = $this->loaded($this->publishedWithValues());
        $first->remindToRenew(self::now());
        $second = $this->loaded($first);
        self::assertTrue($second->remindToRenew(self::now()), 'Control: the second run decided on the same stale facts.');

        self::assertTrue($this->listings->saveRenewalReminder($first));
        self::assertFalse($this->listings->saveRenewalReminder($second));
    }

    public function testClaimingAListingThatWasNeverMarkedIsALogicError(): void
    {
        $listing = $this->loaded($this->publishedWithValues());

        $this->expectException(\LogicException::class);
        $this->listings->saveRenewalReminder($listing);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Functional\Listing;

use App\Domain\Identity\Entity\User;
use App\Domain\Identity\ValueObject\Email;
use App\Tests\Factory\UserFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Uid\Uuid;

/**
 * seller-contact-relay AC-27: `muzbar:listing:spam-reports`, the owner's read of reports — ids only,
 * read-only, most-reported first. Rows are inserted raw: the command reads a table, and the fixture
 * needs reports at chosen instants.
 */
final class SpamReportsCommandTest extends KernelTestCase
{
    private Connection $db;
    private CommandTester $command;
    private User $bob;
    private User $carol;
    private User $dave;

    protected function setUp(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
        $this->command = new CommandTester((new Application(self::$kernel ?? self::fail('No kernel.')))->find('muzbar:listing:spam-reports'));

        $this->bob = UserFactory::createOne(['email' => Email::fromString('bob-reports@example.test')]);
        $this->carol = UserFactory::createOne(['email' => Email::fromString('carol-reports@example.test')]);
        $this->dave = UserFactory::createOne(['email' => Email::fromString('dave-reports@example.test')]);
    }

    private function enquiry(User $buyer, ?string $reportedAt): void
    {
        $this->db->executeStatement(
            "INSERT INTO listing_enquiry (id, listing_id, seller_id, buyer_id, sent_at, reported_at) VALUES (?, ?, ?, ?, '2026-11-30 10:00:00+00', ?)",
            [Uuid::v7()->toRfc4122(), Uuid::v7()->toRfc4122(), Uuid::v7()->toRfc4122(), $buyer->id()->toString(), $reportedAt],
        );
    }

    /** Bob reported on 2 of 3 (last 2026-12-01 10:00), Carol on 1 of 1 (later still), Dave on none of 2. */
    private function theSpecsFixture(): void
    {
        $this->enquiry($this->bob, '2026-12-01 09:00:00+00');
        $this->enquiry($this->bob, '2026-12-01 10:00:00+00');
        $this->enquiry($this->bob, null);
        $this->enquiry($this->carol, '2026-12-01 11:00:00+00');
        $this->enquiry($this->dave, null);
        $this->enquiry($this->dave, null);
    }

    /** @return list<string> the table's data rows, whitespace squeezed */
    private function rows(): array
    {
        $rows = [];
        foreach (explode("\n", $this->command->getDisplay()) as $line) {
            if (str_contains($line, '-') && 1 === preg_match('/[0-9a-f]{8}-[0-9a-f]{4}-/', $line)) {
                $rows[] = trim(preg_replace('/[\s|]+/', ' ', $line) ?? '');
            }
        }

        return $rows;
    }

    public function testItListsTheMostReportedBuyerFirstWithCountsAndTheLastReportTime(): void
    {
        $this->theSpecsFixture();

        $exit = $this->command->execute([]);

        self::assertSame(Command::SUCCESS, $exit);
        $rows = $this->rows();
        self::assertCount(2, $rows, $this->command->getDisplay());
        self::assertStringStartsWith($this->bob->id()->toString().' 2 3 2026-12-01 10:00:00', $rows[0]);
        self::assertStringStartsWith($this->carol->id()->toString().' 1 1 2026-12-01 11:00:00', $rows[1]);
    }

    public function testABuyerWithNoReportsIsAbsent(): void
    {
        $this->theSpecsFixture();

        $this->command->execute([]);

        self::assertStringNotContainsString($this->dave->id()->toString(), $this->command->getDisplay());
    }

    public function testWithNoReportsAtAllItSaysSo(): void
    {
        $this->enquiry($this->dave, null);

        $exit = $this->command->execute([]);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertStringContainsString('No spam reports.', $this->command->getDisplay());
        self::assertSame([], $this->rows());
    }

    public function testTheLimitOptionKeepsTheMostReportedBuyerOnly(): void
    {
        $this->theSpecsFixture();

        $exit = $this->command->execute(['--limit' => '1']);

        self::assertSame(Command::SUCCESS, $exit);
        $rows = $this->rows();
        self::assertCount(1, $rows);
        self::assertStringStartsWith($this->bob->id()->toString().' ', $rows[0]);
        self::assertStringNotContainsString($this->carol->id()->toString(), $this->command->getDisplay());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badLimits(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-3'];
        yield 'not a number' => ['many'];
    }

    #[DataProvider('badLimits')]
    public function testABadLimitIsRefusedWithoutReadingAnything(string $limit): void
    {
        $this->theSpecsFixture();

        $exit = $this->command->execute(['--limit' => $limit]);

        self::assertSame(Command::INVALID, $exit);
        self::assertSame([], $this->rows());
    }

    public function testItPrintsNoEmailAddressAndOnlyReadsTheTable(): void
    {
        $this->theSpecsFixture();
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $this->command->execute([]);
        } finally {
            $statements = QueryRecordingStatement::uninstall($pdo);
        }

        foreach ([$this->bob, $this->carol, $this->dave] as $user) {
            self::assertStringNotContainsString($user->email()->toString(), $this->command->getDisplay());
        }
        self::assertStringNotContainsString('@', $this->command->getDisplay());
        self::assertNotSame([], $statements, 'The recorder saw no statement, so "only SELECTs" would pass vacuously.');
        foreach ($statements as $sql) {
            self::assertMatchesRegularExpression('/^\s*SELECT\b/i', $sql);
            self::assertStringNotContainsString('identity_user', $sql);
        }
    }

    public function testItChangesNothingInTheTable(): void
    {
        $this->theSpecsFixture();
        $before = $this->db->fetchAllAssociative('SELECT * FROM listing_enquiry ORDER BY id');

        $this->command->execute([]);

        self::assertSame($before, $this->db->fetchAllAssociative('SELECT * FROM listing_enquiry ORDER BY id'));
    }
}

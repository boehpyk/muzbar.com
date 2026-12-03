<?php

declare(strict_types=1);

namespace App\Tests\Functional\Listing;

use App\Application\Listing\Handler\SendRenewalRemindersHandler;
use App\Domain\Identity\Entity\User;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\Port\RenewalReminders;
use App\Infrastructure\Listing\Console\RemindRenewalsCommand;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\Fixture\FrozenClock;
use App\Tests\Fixture\RecordingLogger;
use App\Tests\Fixture\RecordingRenewalReminders;
use App\Tests\Fixture\ThrowingRedisClient;
use App\Tests\Support\ClearsRenewalReminderState;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Predis\ClientInterface as RedisClient;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * `muzbar:listing:remind-renewals` (listing-renewal-reminder AC-11) through `CommandTester` against
 * the real database. The command is built by hand so a recording logger, a frozen clock and a Redis
 * double can be handed to it (the container's are initialised by `setUp()`); one test runs the
 * container's own wiring.
 *
 * **`ClearsRenewalReminderState` is load-bearing**: DAMA does not roll back Redis, and a leftover
 * heartbeat would let "no heartbeat after a failed run" pass or fail by file order.
 */
final class RemindRenewalsCommandTest extends KernelTestCase
{
    use ClearsRenewalReminderState;
    use MailerAssertionsTrait;

    private \DateTimeImmutable $now;
    private User $ann;
    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->clearRenewalReminderState();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
        $this->now = ListingFactory::defaultPublishedAt();
        $this->ann = UserFactory::new()->verified()->create();
    }

    protected function tearDown(): void
    {
        $this->clearRenewalReminderState();

        parent::tearDown();
    }

    /** A listing of Ann's that expires `$expiresIn` seconds after `$this->now`. */
    private function expiringIn(int $expiresIn, string $title = 'Fender Precision V'): string
    {
        return ListingFactory::new()->inCategory(CategoryFactory::createOne())->soldBy($this->ann)->titled($title)
            ->published($this->now->modify(\sprintf('%+d seconds -30 days', $expiresIn)))->create()->id()->toString();
    }

    private function command(?RenewalReminders $reminders = null, ?RedisClient $redis = null, ?RecordingLogger $logger = null): CommandTester
    {
        $clock = new FrozenClock($this->now);
        $listings = self::getContainer()->get(ListingRepository::class);
        $categories = self::getContainer()->get(Categories::class);
        $default = self::getContainer()->get(RenewalReminders::class);
        $realRedis = self::getContainer()->get(RedisClient::class);
        self::assertInstanceOf(ListingRepository::class, $listings);
        self::assertInstanceOf(Categories::class, $categories);
        self::assertInstanceOf(RenewalReminders::class, $default);
        self::assertInstanceOf(RedisClient::class, $realRedis);

        return new CommandTester(new RemindRenewalsCommand(
            new SendRenewalRemindersHandler($listings, $categories, $reminders ?? $default, $clock),
            $redis ?? $realRedis,
            $clock,
            $logger ?? new RecordingLogger(),
        ));
    }

    private function marked(string $id): bool
    {
        return null !== $this->db->fetchOne('SELECT renewal_reminded_for FROM listing_listing WHERE id = ?', [$id]);
    }

    public function testTheContainersOwnWiringRunsTheCommandAndWritesTheHeartbeat(): void
    {
        $tester = new CommandTester((new Application(self::bootKernel()))->find('muzbar:listing:remind-renewals'));

        self::assertSame(Command::SUCCESS, $tester->execute([]));
        self::assertNotNull($this->renewalReminderHeartbeat());
    }

    public function testAnAllZeroRunExitsZeroLogsExactlyOneInfoLineAndWritesTheHeartbeat(): void
    {
        $logger = new RecordingLogger();

        self::assertSame(Command::SUCCESS, $this->command(logger: $logger)->execute([]));

        self::assertSame(1, $logger->count(), 'A quiet run must still log exactly one line.');
        $record = $logger->last();
        self::assertSame('info', $record['level']);
        self::assertSame(0, $record['context']['reminded'] ?? null);
        self::assertSame(0, $record['context']['skipped'] ?? null);
        self::assertFalse($record['context']['truncated'] ?? null);
        self::assertSame($this->now->format(\DateTimeInterface::ATOM), $this->renewalReminderHeartbeat());
    }

    public function testARunThatRemindsSaysSoInItsLineAndNeverNamesAnAddressOrAnId(): void
    {
        $id = $this->expiringIn(3 * 86400);
        $logger = new RecordingLogger();

        self::assertSame(Command::SUCCESS, $this->command(logger: $logger)->execute([]));

        self::assertSame(1, $logger->count());
        self::assertSame(1, $logger->last()['context']['reminded'] ?? null);
        self::assertTrue($this->marked($id));
        self::assertEmailCount(1);
        $line = json_encode($logger->all(), \JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($this->ann->email()->toString(), $line);
        self::assertStringNotContainsString($id, $line);
        self::assertStringNotContainsString($this->ann->id()->toString(), $line);
    }

    public function testALimitOfOneWithTwoDueRemindsOneReportsTruncationAndTheNextRunMailsTheOther(): void
    {
        $first = $this->expiringIn(100);
        $second = $this->expiringIn(200);
        $logger = new RecordingLogger();

        self::assertSame(Command::SUCCESS, $this->command(logger: $logger)->execute(['--limit' => '1']));

        self::assertSame(1, $logger->last()['context']['reminded'] ?? null);
        self::assertTrue($logger->last()['context']['truncated'] ?? null);
        self::assertTrue($this->marked($first));
        self::assertFalse($this->marked($second));

        self::assertSame(Command::SUCCESS, $this->command()->execute(['--limit' => '1']));
        self::assertTrue($this->marked($second));
        self::assertEmailCount(2);
    }

    public function testTheLimitOptionIsHonouredNotJustParsed(): void
    {
        $this->expiringIn(100);
        $this->expiringIn(200);
        $this->expiringIn(300);

        $this->command()->execute(['--limit' => '2']);

        self::assertEmailCount(2);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function badLimits(): iterable
    {
        yield 'zero' => ['0'];
        yield 'negative' => ['-1'];
        yield 'fraction' => ['1.5'];
        yield 'exponent' => ['1e3'];
        yield 'words' => ['many'];
        yield 'empty' => [''];
    }

    #[DataProvider('badLimits')]
    public function testABadLimitExitsWithInvalidAndRunsNothing(string $limit): void
    {
        $id = $this->expiringIn(100);
        $logger = new RecordingLogger();

        self::assertSame(Command::INVALID, $this->command(logger: $logger)->execute(['--limit' => $limit]));

        self::assertFalse($this->marked($id));
        self::assertSame(0, $logger->count());
        self::assertNull($this->renewalReminderHeartbeat());
        self::assertEmailCount(0);
    }

    public function testAFailedRunThrowsLogsNoRunLineAndWritesNoHeartbeat(): void
    {
        $id = $this->expiringIn(100);
        $logger = new RecordingLogger();

        try {
            $this->command(RecordingRenewalReminders::failing(), logger: $logger)->execute([]);
            self::fail('The run swallowed the failure.');
        } catch (\RuntimeException $e) {
            self::assertSame('The mail port is down.', $e->getMessage());
        }

        self::assertNull($this->renewalReminderHeartbeat(), 'A heartbeat for a failed run says "alive" about a job that is not.');
        self::assertSame(0, $logger->count());
        self::assertFalse($this->marked($id), 'The claim must have rolled back with the failed mail.');
    }

    public function testWithRedisUnavailableTheRunStillMailsLogsOneWarningAndExitsZero(): void
    {
        $id = $this->expiringIn(100);
        $logger = new RecordingLogger();

        $exit = $this->command(redis: new ThrowingRedisClient(RemindRenewalsCommand::HEARTBEAT_KEY), logger: $logger)->execute([]);

        self::assertSame(Command::SUCCESS, $exit);
        self::assertTrue($this->marked($id));
        self::assertEmailCount(1);
        $warnings = array_filter($logger->all(), static fn (array $r): bool => 'warning' === $r['level']);
        self::assertCount(1, $warnings);
        self::assertNull($this->renewalReminderHeartbeat());
    }
}

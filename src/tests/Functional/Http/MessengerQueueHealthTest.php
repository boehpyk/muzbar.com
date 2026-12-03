<?php

declare(strict_types=1);

namespace App\Tests\Functional\Http;

use App\Domain\Shared\Port\Clock;
use App\Infrastructure\Shared\Clock\SystemClock;
use App\Tests\Fixture\QueryRecordingStatement;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\Stamp\DelayStamp;

/**
 * `/health/ready`'s `jobs.messenger` section (ops-queue-age-readiness, AC-1 to AC-14) — reported,
 * never gated on.
 *
 * Rows are written through the REAL `async` / `failed` transport services, so the table and queue
 * names are pinned to `messenger.yaml` rather than to a copy of them. No test here INSERTs by hand
 * and none UPDATEs a row: `available_at` / `delivered_at` are read back from what the transport wrote,
 * and the clock (a `MovableClock`, whole seconds) is moved relative to them instead. The only raw SQL is
 * the read-back SELECT and AC-13's table rename, which is the failure being simulated.
 */
final class MessengerQueueHealthTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $db;
    private MovableClock $clock;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->db = self::getContainer()->get(Connection::class);
        // A container service can be replaced only once, so one movable clock is installed here and
        // `freeze()` re-points it. Starts at the real (whole-second) now.
        $this->clock = new MovableClock(new \DateTimeImmutable('now', new \DateTimeZone('UTC')));
        self::getContainer()->set(SystemClock::class, $this->clock);
    }

    public function testTheSectionHasExactlyTheFourKeysInOrderAndLeavesPruningAlone(): void
    {
        $body = $this->ready();

        self::assertSame(['stale', 'oldest_due_age_seconds', 'due', 'failed'], array_keys($this->messenger($body)));
        self::assertIsArray($body['jobs']);
        self::assertSame(['challenge_pruning', 'messenger', 'renewal_reminders'], array_keys($body['jobs']));
        self::assertIsArray($body['jobs']['challenge_pruning']);
        self::assertSame(
            ['last_run', 'age_seconds', 'overdue_verification', 'overdue_reset', 'stale'],
            array_keys($body['jobs']['challenge_pruning']),
        );
    }

    public function testAnEmptyQueueIsNotStaleAndHasNoAge(): void
    {
        $body = $this->ready();

        self::assertResponseStatusCodeSame(200);
        self::assertSame(
            ['stale' => false, 'oldest_due_age_seconds' => null, 'due' => 0, 'failed' => 0],
            $this->messenger($body),
        );
    }

    public function testFreshMailIsDueButNotStale(): void
    {
        $this->send('async');
        $this->freeze($this->availableAt()->modify('+60 seconds'));

        self::assertSame(
            ['stale' => false, 'oldest_due_age_seconds' => 60, 'due' => 1, 'failed' => 0],
            $this->messenger($this->ready()),
        );
    }

    public function testSixHundredSecondsIsNotStale(): void
    {
        $this->send('async');
        $this->freeze($this->availableAt()->modify('+600 seconds'));

        $section = $this->messenger($this->ready());

        self::assertSame(600, $section['oldest_due_age_seconds']);
        self::assertFalse($section['stale']);
    }

    public function testSixHundredAndOneSecondsIsStale(): void
    {
        $this->send('async');
        $this->freeze($this->availableAt()->modify('+601 seconds'));

        $section = $this->messenger($this->ready());

        self::assertSame(601, $section['oldest_due_age_seconds']);
        self::assertTrue($section['stale']);
    }

    public function testAStaleQueueWithFailedMessagesStillAnswersTwoHundredAndReady(): void
    {
        $this->send('async');
        $this->send('failed');
        $this->freeze($this->availableAt('default')->modify('+700 seconds'));

        $body = $this->ready();

        self::assertResponseStatusCodeSame(200);
        self::assertSame('ready', $body['status']);
        $section = $this->messenger($body);
        self::assertTrue($section['stale']);
        self::assertSame(1, $section['failed']);
    }

    public function testTheOldestDueMessageDecidesTheAge(): void
    {
        // Two sends 670 s apart in `available_at`: clock at the older one + 700 s makes them 700 s
        // and ~30 s old. (Delays rather than UPDATEs, so the transport writes both rows.)
        $this->send('async', 0);
        $this->send('async', 670);
        $older = $this->availableAt('default');
        $this->freeze($older->modify('+700 seconds'));

        $section = $this->messenger($this->ready());

        self::assertSame(700, $section['oldest_due_age_seconds']);
        self::assertSame(2, $section['due']);
        self::assertTrue($section['stale']);
    }

    public function testADelayedRetryIsNotDueUntilItsAvailableAtAndIsAgedFromThere(): void
    {
        $this->send('async', 20 * 60);
        $availableAt = $this->availableAt();

        $this->freeze($availableAt->modify('-5 minutes'));
        $before = $this->messenger($this->ready());
        self::assertSame(0, $before['due']);
        self::assertNull($before['oldest_due_age_seconds']);
        self::assertFalse($before['stale']);

        $this->freeze($availableAt->modify('+300 seconds'));
        $after = $this->messenger($this->ready());
        self::assertSame(1, $after['due']);
        self::assertSame(300, $after['oldest_due_age_seconds']);
        self::assertFalse($after['stale']);
    }

    public function testAMessageHeldByALiveWorkerIsNotDue(): void
    {
        $deliveredAt = $this->claimOne();
        $this->freeze($deliveredAt->modify('+700 seconds'));

        $section = $this->messenger($this->ready());

        self::assertSame(0, $section['due']);
        self::assertNull($section['oldest_due_age_seconds']);
        self::assertFalse($section['stale']);
    }

    public function testAMessageHeldForExactlyTheRedeliverTimeoutIsStillNotDue(): void
    {
        $deliveredAt = $this->claimOne();
        $this->freeze($deliveredAt->modify('+3600 seconds'));

        self::assertSame(0, $this->messenger($this->ready())['due']);
    }

    public function testAMessageStrandedPastTheRedeliverTimeoutIsDueAndStale(): void
    {
        $deliveredAt = $this->claimOne();
        $this->freeze($deliveredAt->modify('+3601 seconds'));

        $section = $this->messenger($this->ready());

        self::assertSame(1, $section['due']);
        self::assertTrue($section['stale']);
    }

    public function testAFailedMessageIsCountedAndIsNotDue(): void
    {
        $this->send('failed');
        $this->freeze($this->availableAt('failed')->modify('+1 hour'));

        self::assertSame(
            ['stale' => false, 'oldest_due_age_seconds' => null, 'due' => 0, 'failed' => 1],
            $this->messenger($this->ready()),
        );
    }

    public function testTheRawBodyCarriesTheStaleKeywordTheExternalMonitorMatches(): void
    {
        $this->send('async');
        $availableAt = $this->availableAt();

        $this->freeze($availableAt->modify('+601 seconds'));
        $this->ready();
        self::assertStringContainsString('"messenger":{"stale":true', $this->raw());

        $this->freeze($availableAt->modify('+60 seconds'));
        $this->ready();
        self::assertStringContainsString('"messenger":{"stale":false', $this->raw());
    }

    public function testTheAgeIsIndependentOfTheServersDefaultTimezone(): void
    {
        $this->send('async');
        $this->freeze($this->availableAt()->modify('+60 seconds'));

        $before = date_default_timezone_get();
        date_default_timezone_set('America/New_York');
        try {
            $section = $this->messenger($this->ready());
        } finally {
            date_default_timezone_set($before);
        }

        self::assertSame(60, $section['oldest_due_age_seconds']);
        self::assertSame(1, $section['due']);
    }

    public function testAnUnreadableTableIsReportedStaleWithNullsAndNeverA500(): void
    {
        // DDL is transactional in PostgreSQL, so DAMA rolls the rename back.
        $this->db->executeStatement('ALTER TABLE messenger_messages RENAME TO messenger_messages_gone');

        $body = $this->ready();

        self::assertResponseStatusCodeSame(200);
        self::assertSame('ready', $body['status']);
        self::assertSame(
            ['stale' => true, 'oldest_due_age_seconds' => null, 'due' => null, 'failed' => null],
            $this->messenger($body),
        );
    }

    public function testTheSectionIssuesExactlyOneStatementAgainstTheMessageTable(): void
    {
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);

        QueryRecordingStatement::install($pdo);
        try {
            $this->ready();
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        self::assertNotSame([], $sql, 'Control: the recorder saw the request.');
        self::assertCount(
            1,
            array_filter($sql, static fn (string $s): bool => str_contains($s, 'messenger_messages')),
        );
    }

    private function send(string $transport, int $delaySeconds = 0): void
    {
        $envelope = new Envelope(new \stdClass());
        if ($delaySeconds > 0) {
            $envelope = $envelope->with(new DelayStamp($delaySeconds * 1000));
        }
        $this->transport($transport)->send($envelope);
    }

    private function transport(string $name): DoctrineTransport
    {
        $transport = self::getContainer()->get('messenger.transport.'.$name);
        self::assertInstanceOf(DoctrineTransport::class, $transport);

        return $transport;
    }

    /**
     * Claims the one queued message exactly as a running worker does (`get()` sets `delivered_at`),
     * and returns the `delivered_at` it wrote.
     */
    private function claimOne(): \DateTimeImmutable
    {
        $this->send('async');
        self::assertCount(1, $this->transport('async')->get());

        $raw = $this->db->fetchOne("SELECT delivered_at FROM messenger_messages WHERE queue_name = 'default'");
        self::assertIsString($raw);

        return new \DateTimeImmutable($raw, new \DateTimeZone('UTC'));
    }

    /** The transport writes `available_at` as UTC wall time; the sub-second rounding is its own. */
    private function availableAt(string $queue = 'default'): \DateTimeImmutable
    {
        $raw = $this->db->fetchOne(
            'SELECT MIN(available_at) FROM messenger_messages WHERE queue_name = ?',
            [$queue],
        );
        self::assertIsString($raw);

        return new \DateTimeImmutable($raw, new \DateTimeZone('UTC'));
    }

    private function freeze(\DateTimeImmutable $now): void
    {
        $this->clock->at($now);
    }

    /** @return array<mixed> */
    private function ready(): array
    {
        $this->client->request('GET', '/health/ready');
        $decoded = json_decode($this->raw(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        return $decoded;
    }

    private function raw(): string
    {
        $content = $this->client->getResponse()->getContent();
        self::assertIsString($content);

        return $content;
    }

    /**
     * @param array<mixed> $body
     *
     * @return array<mixed>
     */
    private function messenger(array $body): array
    {
        self::assertIsArray($body['jobs']);
        self::assertIsArray($body['jobs']['messenger']);

        return $body['jobs']['messenger'];
    }
}

/** A `Clock` a test can move between requests; whole seconds and UTC, as the port demands. */
final class MovableClock implements Clock
{
    public function __construct(private \DateTimeImmutable $now)
    {
        $this->at($now);
    }

    public function at(\DateTimeImmutable $now): void
    {
        $this->now = $now->setTimezone(new \DateTimeZone('UTC'))->setTime(
            (int) $now->setTimezone(new \DateTimeZone('UTC'))->format('H'),
            (int) $now->setTimezone(new \DateTimeZone('UTC'))->format('i'),
            (int) $now->setTimezone(new \DateTimeZone('UTC'))->format('s'),
        );
    }

    public function now(): \DateTimeImmutable
    {
        return $this->now;
    }
}

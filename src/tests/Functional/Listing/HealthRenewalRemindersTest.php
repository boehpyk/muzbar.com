<?php

declare(strict_types=1);

namespace App\Tests\Functional\Listing;

use App\Infrastructure\Listing\Console\RemindRenewalsCommand;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Fixture\MovableClock;
use App\Tests\Support\ClearsRenewalReminderState;
use Doctrine\DBAL\Connection;
use Predis\ClientInterface as RedisClient;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * `/health/ready`'s `jobs.renewal_reminders` (listing-renewal-reminder AC-12) — reported, never gated
 * on. Time is a `MovableClock`; the heartbeat is written through the same Redis key the command uses.
 */
final class HealthRenewalRemindersTest extends WebTestCase
{
    use ClearsRenewalReminderState;

    private const int GRACE = 10800;

    private KernelBrowser $client;
    private MovableClock $clock;
    private \DateTimeImmutable $now;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->client->disableReboot();
        $this->clock = MovableClock::install(self::getContainer());
        $this->now = ListingFactory::defaultPublishedAt();
        $this->clock->at($this->now);
        $this->clearRenewalReminderState();
    }

    protected function tearDown(): void
    {
        $this->clearRenewalReminderState();

        parent::tearDown();
    }

    /**
     * @return array<mixed>
     */
    private function section(): array
    {
        $this->client->request('GET', '/health/ready');
        $body = json_decode((string) $this->client->getResponse()->getContent(), true, flags: \JSON_THROW_ON_ERROR);
        self::assertIsArray($body);
        self::assertIsArray($body['jobs']);
        $section = $body['jobs']['renewal_reminders'] ?? null;
        self::assertIsArray($section);

        /* @var array<string, mixed> $section */
        return $section;
    }

    /** A published listing of nobody's that expires `$secondsFromNow` after the clock. */
    private function expiringIn(int $secondsFromNow): void
    {
        ListingFactory::new()->inCategory(CategoryFactory::createOne())
            ->published($this->now->modify(\sprintf('%+d seconds -30 days', $secondsFromNow)))->create();
    }

    public function testTheSectionHasExactlyTheFourKeysInOrderStaleFirst(): void
    {
        self::assertSame(['stale', 'last_run', 'age_seconds', 'overdue'], array_keys($this->section()));
        self::assertStringContainsString('"renewal_reminders":{"stale":', (string) $this->client->getResponse()->getContent());
    }

    public function testNoHeartbeatIsStaleAndAnswersTwoHundred(): void
    {
        $section = $this->section();

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($section['stale']);
        self::assertNull($section['last_run']);
        self::assertNull($section['age_seconds']);
    }

    public function testAHeartbeatExactlyTenThousandEightHundredSecondsOldIsNotStale(): void
    {
        $this->setRenewalReminderHeartbeat($this->now->modify(\sprintf('-%d seconds', self::GRACE)));

        $section = $this->section();

        self::assertFalse($section['stale']);
        self::assertSame(self::GRACE, $section['age_seconds']);
        self::assertSame($this->now->modify(\sprintf('-%d seconds', self::GRACE))->format(\DateTimeInterface::ATOM), $section['last_run']);
    }

    public function testAHeartbeatOneSecondOlderIsStaleYetTheStatusStaysTwoHundred(): void
    {
        $this->setRenewalReminderHeartbeat($this->now->modify(\sprintf('-%d seconds', self::GRACE + 1)));

        $section = $this->section();

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($section['stale']);
        self::assertSame(self::GRACE + 1, $section['age_seconds']);
    }

    public function testAGarbledHeartbeatIsStale(): void
    {
        $redis = self::getContainer()->get(RedisClient::class);
        self::assertInstanceOf(RedisClient::class, $redis);
        $redis->set(RemindRenewalsCommand::HEARTBEAT_KEY, 'not a date');

        $section = $this->section();

        self::assertResponseStatusCodeSame(200);
        self::assertTrue($section['stale']);
        self::assertNull($section['last_run']);
    }

    public function testOverdueCountsListingsDueForMoreThanThreeHoursAndNotOneSecondLess(): void
    {
        // expires_at = now + 3 d - 3 h: due for exactly 3 h -> overdue (<= now + 3 d - 3 h).
        $this->expiringIn(3 * 86400 - self::GRACE);
        // One second later: due for 2 h 59 m 59 s -> not overdue.
        $this->expiringIn(3 * 86400 - self::GRACE + 1);
        // Not due at all.
        $this->expiringIn(3 * 86400 + 1);

        self::assertSame(1, $this->section()['overdue']);
    }

    public function testAnExpiredOrAlreadyRemindedListingIsNotOverdue(): void
    {
        $this->expiringIn(-1);
        $this->expiringIn(86400);
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $db->executeStatement('UPDATE listing_listing SET renewal_reminded_for = expires_at');

        self::assertSame(0, $this->section()['overdue']);
    }

    public function testOverdueFollowsTheMovedClock(): void
    {
        $this->expiringIn(3 * 86400);
        self::assertSame(0, $this->section()['overdue']);

        $this->clock->at($this->now->modify(\sprintf('+%d seconds', self::GRACE)));

        self::assertSame(1, $this->section()['overdue']);
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Notification;

use App\Application\Notification\Command\MatchSearchAlerts;
use App\Domain\Listing\Event\ListingPublished;
use App\Domain\Listing\ValueObject\CategoryId;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\SellerId;
use App\Infrastructure\Notification\EventListener\MatchAlertsOnListingPublished;
use App\Tests\Fixture\RecordingLogger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Messenger\MessageBusInterface;

/** search-alert-match AC-14: the listener only enqueues, and never fails the publish. */
final class MatchAlertsOnListingPublishedTest extends TestCase
{
    private const string LISTING = '018f5b2a-0000-7000-8000-0000000000f1';
    private const string SELLER = '018f5b2a-0000-7000-8000-0000000000a1';

    private function event(): ListingPublished
    {
        return new ListingPublished(
            ListingId::fromString(self::LISTING),
            SellerId::fromString(self::SELLER),
            CategoryId::fromString('018f5b2a-0000-7000-8000-0000000000c1'),
            new \DateTimeImmutable('2026-12-04 09:00:00', new \DateTimeZone('UTC')),
        );
    }

    public function testItDispatchesExactlyOneMatchMessageCarryingTheEventsIds(): void
    {
        $bus = new class implements MessageBusInterface {
            /** @var list<object> */
            public array $dispatched = [];

            public function dispatch(object $message, array $stamps = []): Envelope
            {
                $this->dispatched[] = $message;

                return new Envelope($message);
            }
        };
        $logger = new RecordingLogger();

        (new MatchAlertsOnListingPublished($bus, $logger))($this->event());

        self::assertCount(1, $bus->dispatched);
        $message = $bus->dispatched[0];
        self::assertInstanceOf(MatchSearchAlerts::class, $message);
        self::assertSame(self::LISTING, $message->listingId);
        self::assertSame(self::SELLER, $message->sellerId);
        self::assertSame(0, $logger->count());
    }

    public function testAFailingBusIsCaughtAndLoggedOnceAtErrorWithBothIds(): void
    {
        $bus = new class implements MessageBusInterface {
            public function dispatch(object $message, array $stamps = []): Envelope
            {
                throw new \RuntimeException('connection refused');
            }
        };
        $logger = new RecordingLogger();

        (new MatchAlertsOnListingPublished($bus, $logger))($this->event());

        self::assertSame(1, $logger->count());
        $record = $logger->last();
        self::assertSame('error', $record['level']);
        self::assertSame(self::LISTING, $record['context']['listing_id'] ?? null);
        self::assertSame(self::SELLER, $record['context']['seller_id'] ?? null);
    }
}

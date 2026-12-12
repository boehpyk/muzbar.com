<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Notification;

use App\Domain\Notification\Entity\SearchAlert;
use App\Domain\Notification\Exception\NotTheSubscriber;
use App\Domain\Notification\Exception\SearchAlertAlreadyExists;
use App\Domain\Notification\Exception\TooManySearchAlerts;
use App\Domain\Notification\ValueObject\AlertCriteria;
use App\Domain\Notification\ValueObject\SearchAlertId;
use App\Domain\Notification\ValueObject\SellerId;
use App\Domain\Notification\ValueObject\SubscriberId;
use PHPUnit\Framework\TestCase;

/** search-alert-subscribe AC-5 (subscribe), AC-6 (N-4 before N-5) and AC-7 (N-7). */
final class SearchAlertTest extends TestCase
{
    private const string ANN = '018f5b2a-0000-7000-8000-0000000000a1';
    private const string BOB = '018f5b2a-0000-7000-8000-0000000000b2';

    private function criteria(): AlertCriteria
    {
        return AlertCriteria::fromQuery(null, [], [], [], 'jazz', []);
    }

    private function now(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('2026-12-03 10:00:00', new \DateTimeZone('UTC'));
    }

    private function subscribe(int $held, bool $sameHeld): SearchAlert
    {
        return SearchAlert::subscribe(
            SearchAlertId::fromString('018f5b2a-0000-7000-8000-0000000000e1'),
            SubscriberId::fromString(self::ANN),
            $this->criteria(),
            $held,
            $sameHeld,
            $this->now(),
        );
    }

    // ---------------------------------------------------------------- AC-5

    public function testSubscribingReturnsAnAlertHoldingWhatItWasGiven(): void
    {
        $alert = $this->subscribe(0, false);

        self::assertSame('018f5b2a-0000-7000-8000-0000000000e1', $alert->id()->toString());
        self::assertSame(self::ANN, $alert->subscriberId()->toString());
        self::assertTrue($this->criteria()->equals($alert->criteria()));
        self::assertEquals($this->now(), $alert->createdAt());
        self::assertSame($this->criteria()->key(), $alert->criteriaKey());
    }

    public function testTheAggregateRecordsNoEvents(): void
    {
        self::assertSame([], class_uses(SearchAlert::class));
        self::assertFalse((new \ReflectionClass(SearchAlert::class))->hasMethod('releaseEvents'));
    }

    // ---------------------------------------------------------------- AC-6

    public function testTheSameSearchIsRefusedEvenWithTheCapReached(): void
    {
        $this->expectException(SearchAlertAlreadyExists::class);

        $this->subscribe(SearchAlert::MAX_ALERTS, true);
    }

    public function testTheSameSearchIsRefusedBelowTheCapToo(): void
    {
        $this->expectException(SearchAlertAlreadyExists::class);

        $this->subscribe(0, true);
    }

    public function testNineteenHeldStillAllowsAnotherAndTwentyDoesNot(): void
    {
        self::assertSame(20, SearchAlert::MAX_ALERTS);
        self::assertSame(self::ANN, $this->subscribe(19, false)->subscriberId()->toString());

        $this->expectException(TooManySearchAlerts::class);

        $this->subscribe(20, false);
    }

    // ---------------------------------------------------------------- AC-7

    public function testItsSubscriberMayCancelEvenThroughAnotherInstanceOfTheSameId(): void
    {
        $this->subscribe(0, false)->assertCancellableBy(SubscriberId::fromString(self::ANN));

        $this->expectNotToPerformAssertions();
    }

    public function testAnotherSubscriberMayNot(): void
    {
        $alert = $this->subscribe(0, false);

        $this->expectException(NotTheSubscriber::class);

        $alert->assertCancellableBy(SubscriberId::fromString(self::BOB));
    }

    // ---------------------------------------------------------------- AC-4 (N-10)

    public function testAListingByTheSubscriberIsOwn(): void
    {
        self::assertTrue($this->subscribe(0, false)->isOwnListing(SellerId::fromString(self::ANN)));
    }

    public function testAListingBySomeoneElseIsNotOwn(): void
    {
        self::assertFalse($this->subscribe(0, false)->isOwnListing(SellerId::fromString(self::BOB)));
    }

    public function testACaseVariantOfTheSubscribersIdIsStillOwn(): void
    {
        $alert = SearchAlert::subscribe(
            SearchAlertId::fromString('018f5b2a-0000-7000-8000-0000000000e1'),
            SubscriberId::fromString('018F5B2A-0000-7000-8000-0000000000A1'),
            $this->criteria(),
            0,
            false,
            $this->now(),
        );

        self::assertTrue($alert->isOwnListing(SellerId::fromString(self::ANN)));
    }
}

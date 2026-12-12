<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Notification;

use App\Application\Notification\Command\MatchSearchAlerts;
use App\Application\Notification\Exception\AlertsNotNotified;
use App\Application\Notification\Handler\MatchSearchAlertsHandler;
use App\Domain\Notification\Entity\SearchAlert;
use App\Domain\Notification\Port\AlertNotices;
use App\Domain\Notification\Port\SearchAlertRepository;
use App\Domain\Notification\Port\SearchCriteria;
use App\Domain\Notification\Port\Subscribers;
use App\Domain\Notification\ValueObject\AlertCriteria;
use App\Domain\Notification\ValueObject\ListingId;
use App\Domain\Notification\ValueObject\MatchedListing;
use App\Domain\Notification\ValueObject\SearchAlertId;
use App\Domain\Notification\ValueObject\SubscriberId;
use App\Tests\Fixture\FrozenClock;
use PHPUnit\Framework\TestCase;

/**
 * search-alert-match AC-5 (the per-alert order, `tell()` only inside `once()`) and AC-6 (failure
 * isolation, one `AlertsNotNotified` with ids only). Recording doubles for every port, no kernel.
 */
final class MatchSearchAlertsHandlerTest extends TestCase
{
    private const string LISTING = '018f5b2a-0000-7000-8000-0000000000f1';
    private const string SELLER = '018f5b2a-0000-7000-8000-0000000000a1';
    private const string ANN = self::SELLER; // Ann is also the seller of the listing in the "own" cases
    private const string BOB = '018f5b2a-0000-7000-8000-0000000000b2';
    private const string CAROL = '018f5b2a-0000-7000-8000-0000000000c3';
    private const string DAVE = '018f5b2a-0000-7000-8000-0000000000d4';

    /** @var list<string> */
    private array $log = [];
    private bool $insideOnce = false;
    /** @var list<string> alert ids whose keptOf() says "dormant" */
    private array $dormant = [];
    /** @var list<string> alert ids that match the listing */
    private array $matching = [];
    /** @var list<string> alert ids whose matching() throws */
    private array $matchingThrows = [];
    /** @var list<string> alert ids whose tell() throws */
    private array $tellThrows = [];
    /** @var list<\DateTimeImmutable> */
    private array $claimedAt = [];

    private function alert(string $n, string $subscriber): SearchAlert
    {
        return SearchAlert::subscribe(
            SearchAlertId::fromString('018f5b2a-0000-7000-8000-00000000e'.str_pad($n, 3, '0', \STR_PAD_LEFT)),
            SubscriberId::fromString($subscriber),
            AlertCriteria::fromQuery(null, [], [], [], 'jazz'.$n, []),
            0,
            false,
            new \DateTimeImmutable('2026-12-03 10:00:00', new \DateTimeZone('UTC')),
        );
    }

    /**
     * @param list<SearchAlert> $alerts
     */
    private function handle(array $alerts): void
    {
        $this->log = [];
        $test = $this;

        $repository = new class($alerts) implements SearchAlertRepository {
            /** @param list<SearchAlert> $alerts */
            public function __construct(private array $alerts)
            {
            }

            public function all(): array
            {
                return $this->alerts;
            }

            public function nextIdentity(): SearchAlertId
            {
                throw new \LogicException('unused');
            }

            public function get(SearchAlertId $id): SearchAlert
            {
                throw new \LogicException('unused');
            }

            public function save(SearchAlert $alert): void
            {
                throw new \LogicException('unused');
            }

            public function remove(SearchAlertId $id): void
            {
                throw new \LogicException('unused');
            }

            public function countFor(SubscriberId $subscriber): int
            {
                throw new \LogicException('unused');
            }

            public function existsFor(SubscriberId $subscriber, string $criteriaKey): bool
            {
                throw new \LogicException('unused');
            }

            public function ownedBy(SubscriberId $subscriber): array
            {
                throw new \LogicException('unused');
            }
        };

        // Each alert carries distinct criteria (text `jazz<n>`), so a double identifies it by those.
        $search = new class($this) implements SearchCriteria {
            public function __construct(private MatchSearchAlertsHandlerTest $t)
            {
            }

            public function keptOf(AlertCriteria $criteria): array
            {
                $id = $this->t->idOf($criteria);
                $this->t->record('keptOf:'.$id);

                return \in_array($id, $this->t->dormantIds(), true) ? [] : $criteria->toQuery();
            }

            public function matching(AlertCriteria $criteria, ListingId $listing): ?MatchedListing
            {
                $id = $this->t->idOf($criteria);
                $this->t->record('matching:'.$id);

                if (\in_array($id, $this->t->matchingThrowsIds(), true)) {
                    throw new \RuntimeException('matching blew up for '.$id.' secret@example.test');
                }

                return \in_array($id, $this->t->matchingIds(), true) ? new MatchedListing($listing, 'Jazz bass', '300.00', 'EUR') : null;
            }
        };

        $notices = new class($this) implements AlertNotices {
            public function __construct(private MatchSearchAlertsHandlerTest $t)
            {
            }

            public function once(SubscriberId $subscriber, ListingId $listing, \DateTimeImmutable $at, callable $tell): bool
            {
                $this->t->record('once:'.$subscriber->toString().':'.$listing->toString());
                $this->t->claimed($at);
                $this->t->enter();
                try {
                    $tell();
                } finally {
                    $this->t->leave();
                }

                return true;
            }
        };

        $subscribers = new class($this) implements Subscribers {
            public function __construct(private MatchSearchAlertsHandlerTest $t)
            {
            }

            public function tell(SearchAlert $alert, MatchedListing $listing): void
            {
                $this->t->record('tell:'.$alert->id()->toString().($this->t->isInsideOnce() ? '' : ':OUTSIDE'));

                if (\in_array($alert->id()->toString(), $this->t->tellThrowsIds(), true)) {
                    throw new \RuntimeException('smtp down for secret@example.test');
                }
            }
        };

        $this->alertsInRun = $alerts;
        (new MatchSearchAlertsHandler($repository, $search, $notices, $subscribers, new FrozenClock(new \DateTimeImmutable('2026-12-04 09:30:00', new \DateTimeZone('UTC')))))(new MatchSearchAlerts(self::LISTING, self::SELLER));
    }

    // -- plumbing the anonymous doubles use (public: they are other classes) -------------------

    /** @var list<SearchAlert> */
    private array $alertsInRun = [];

    /** @internal */
    public function idOf(AlertCriteria $criteria): string
    {
        foreach ($this->alertsInRun as $alert) {
            if ($alert->criteria()->equals($criteria)) {
                return $alert->id()->toString();
            }
        }

        throw new \LogicException('Unknown criteria.');
    }

    /** @internal */
    public function record(string $line): void
    {
        $this->log[] = $line;
    }

    /** @internal */
    public function claimed(\DateTimeImmutable $at): void
    {
        $this->claimedAt[] = $at;
    }

    /** @internal */
    public function enter(): void
    {
        $this->insideOnce = true;
    }

    /** @internal */
    public function leave(): void
    {
        $this->insideOnce = false;
    }

    /** @internal */
    public function isInsideOnce(): bool
    {
        return $this->insideOnce;
    }

    /**
     * @internal
     *
     * @return list<string>
     */
    public function dormantIds(): array
    {
        return $this->dormant;
    }

    /**
     * @internal
     *
     * @return list<string>
     */
    public function matchingIds(): array
    {
        return $this->matching;
    }

    /**
     * @internal
     *
     * @return list<string>
     */
    public function matchingThrowsIds(): array
    {
        return $this->matchingThrows;
    }

    /**
     * @internal
     *
     * @return list<string>
     */
    public function tellThrowsIds(): array
    {
        return $this->tellThrows;
    }

    private function id(string $n): string
    {
        return '018f5b2a-0000-7000-8000-00000000e'.str_pad($n, 3, '0', \STR_PAD_LEFT);
    }

    // ---------------------------------------------------------------- AC-5

    public function testAnOwnListingAlertCallsNeitherKeptOfNorMatching(): void
    {
        $this->handle([$this->alert('1', self::ANN)]);

        self::assertSame([], $this->log);
    }

    public function testADormantAlertAsksWhatSearchKeepsAndNeverMatches(): void
    {
        $this->dormant = [$this->id('1')];
        $this->matching = [$this->id('1')];

        $this->handle([$this->alert('1', self::BOB)]);

        self::assertSame(['keptOf:'.$this->id('1')], $this->log);
    }

    public function testAnActiveAlertWithoutAHitNeverClaims(): void
    {
        $this->handle([$this->alert('1', self::BOB)]);

        self::assertSame(['keptOf:'.$this->id('1'), 'matching:'.$this->id('1')], $this->log);
    }

    public function testAHitClaimsThenTellsInsideTheClaimWithTheClocksNow(): void
    {
        $this->matching = [$this->id('1')];

        $this->handle([$this->alert('1', self::BOB)]);

        self::assertSame([
            'keptOf:'.$this->id('1'),
            'matching:'.$this->id('1'),
            'once:'.self::BOB.':'.self::LISTING,
            'tell:'.$this->id('1'),
        ], $this->log, 'Order per alert: N-10, N-9, match, claim then tell — and tell never ":OUTSIDE" once().');
        self::assertEquals([new \DateTimeImmutable('2026-12-04 09:30:00', new \DateTimeZone('UTC'))], $this->claimedAt);
    }

    public function testTheOrderHoldsAlertByAlertAcrossAMixedRun(): void
    {
        $this->dormant = [$this->id('3')];
        $this->matching = [$this->id('2'), $this->id('4')];

        $this->handle([
            $this->alert('1', self::ANN),
            $this->alert('2', self::BOB),
            $this->alert('3', self::CAROL),
            $this->alert('4', self::DAVE),
            $this->alert('5', self::DAVE),
        ]);

        self::assertSame([
            'keptOf:'.$this->id('2'), 'matching:'.$this->id('2'), 'once:'.self::BOB.':'.self::LISTING, 'tell:'.$this->id('2'),
            'keptOf:'.$this->id('3'),
            'keptOf:'.$this->id('4'), 'matching:'.$this->id('4'), 'once:'.self::DAVE.':'.self::LISTING, 'tell:'.$this->id('4'),
            'keptOf:'.$this->id('5'), 'matching:'.$this->id('5'),
        ], $this->log);
    }

    // ---------------------------------------------------------------- AC-6

    public function testAFailingTellDoesNotStopTheOtherAlertsAndIsThrownOnceAfterTheLoop(): void
    {
        $this->matching = [$this->id('1'), $this->id('2'), $this->id('3')];
        $this->tellThrows = [$this->id('2')];

        try {
            $this->handle([$this->alert('1', self::BOB), $this->alert('2', self::CAROL), $this->alert('3', self::DAVE)]);
            self::fail('Expected AlertsNotNotified.');
        } catch (AlertsNotNotified $e) {
            self::assertContains('tell:'.$this->id('1'), $this->log);
            self::assertContains('tell:'.$this->id('3'), $this->log, 'Alert 3 must still be told after alert 2 failed.');
            self::assertStringContainsString(self::LISTING, $e->getMessage());
            self::assertStringContainsString($this->id('2'), $e->getMessage());
            self::assertStringNotContainsString($this->id('1'), $e->getMessage());
            self::assertStringNotContainsString($this->id('3'), $e->getMessage());
            self::assertStringNotContainsString('@', $e->getMessage(), 'Ids only: no address in the message.');
            self::assertStringNotContainsString('jazz', $e->getMessage(), 'Ids only: no criteria in the message.');
            self::assertInstanceOf(\RuntimeException::class, $e->getPrevious());
            self::assertSame('smtp down for secret@example.test', $e->getPrevious()->getMessage());
        }
    }

    public function testAFailingMatchIsIsolatedTheSameWay(): void
    {
        $this->matching = [$this->id('3')];
        $this->matchingThrows = [$this->id('2')];

        try {
            $this->handle([$this->alert('1', self::BOB), $this->alert('2', self::CAROL), $this->alert('3', self::DAVE)]);
            self::fail('Expected AlertsNotNotified.');
        } catch (AlertsNotNotified $e) {
            self::assertContains('tell:'.$this->id('3'), $this->log);
            self::assertStringContainsString($this->id('2'), $e->getMessage());
            self::assertStringContainsString('matching blew up', (string) $e->getPrevious()?->getMessage());
        }
    }

    public function testEveryFailedAlertIsNamedAndThePreviousIsTheFirstFailure(): void
    {
        $this->matching = [$this->id('1'), $this->id('2')];
        $this->tellThrows = [$this->id('1'), $this->id('2')];

        try {
            $this->handle([$this->alert('1', self::BOB), $this->alert('2', self::CAROL)]);
            self::fail('Expected AlertsNotNotified.');
        } catch (AlertsNotNotified $e) {
            self::assertStringContainsString($this->id('1'), $e->getMessage());
            self::assertStringContainsString($this->id('2'), $e->getMessage());
        }
    }

    public function testARunWithNoFailureThrowsNothing(): void
    {
        $this->matching = [$this->id('1')];

        $this->handle([$this->alert('1', self::BOB)]);

        self::assertContains('tell:'.$this->id('1'), $this->log);
    }
}

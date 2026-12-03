<?php

declare(strict_types=1);

namespace App\Domain\Notification\Entity;

use App\Domain\Notification\Exception\NotTheSubscriber;
use App\Domain\Notification\Exception\SearchAlertAlreadyExists;
use App\Domain\Notification\Exception\TooManySearchAlerts;
use App\Domain\Notification\ValueObject\AlertCriteria;
use App\Domain\Notification\ValueObject\SearchAlertId;
use App\Domain\Notification\ValueObject\SubscriberId;

/**
 * A member's wish to be told when a listing matching a search is published (ADR-0033). It refers to
 * its subscriber **by id** (ADR-0009 decision 4) and holds **no address** — slice 14's delivery adapter
 * reads it at send time (D11).
 *
 * THE RULES (the Notification series):
 * - N-1, an alert belongs to exactly one subscriber, fixed at birth.
 * - N-2, its criteria are well-formed and canonical; malformed input is refused, never dropped —
 *   kept by `AlertCriteria::fromQuery()`.
 * - N-3, its criteria are not empty — `AlertCriteria::fromQuery()` again.
 * - N-4, a subscriber holds at most one alert per criteria (by `AlertCriteria::key()`) — decided by
 *   `subscribe()` on a fact; the unique index (subscriber, criteria key) is the backstop.
 * - N-5, a subscriber holds at most `MAX_ALERTS` alerts — `subscribe()` on a fact; no lock, so two
 *   racing new searches may overshoot by one (plan D7, accepted).
 * - N-6, an alert is immutable: no edit — cancel and subscribe again. So no mutator exists.
 * - N-7, only its subscriber may cancel (delete) an alert — `assertCancellableBy()`. Cancel is a
 *   delete, not a state (ADR-0012: an aggregate governs its transitions, not its own non-existence).
 * - N-8, its criteria are never rewritten. An alert from which Search drops any criterion is
 *   **dormant** — shown Paused, matching nothing, never broader. Derived on every read and never
 *   stored: `AlertCriteria::droppedFrom()` is its one definition.
 *
 * No events (D10): nothing reacts to an alert being created or cancelled.
 *
 * Properties are plain `private`, not `readonly` (ADR-0007): Doctrine hydrates them.
 */
final class SearchAlert
{
    public const int MAX_ALERTS = 20;

    private string $criteriaKey;

    private function __construct(
        private SearchAlertId $id,
        private SubscriberId $subscriberId,
        private AlertCriteria $criteria,
        private \DateTimeImmutable $createdAt,
    ) {
        $this->criteriaKey = $criteria->key();
    }

    /**
     * Order: N-4 → N-5 → construct. N-4 first, so re-subscribing to a search already held at the cap
     * is "you already have it", not "too many".
     *
     * @param int                $held     how many alerts the subscriber holds now
     * @param bool               $sameHeld whether one of them has these criteria (by `key()`)
     * @param \DateTimeImmutable $now      the `Clock` port's now (whole seconds, ADR-0007)
     *
     * @throws SearchAlertAlreadyExists N-4
     * @throws TooManySearchAlerts      N-5
     */
    public static function subscribe(SearchAlertId $id, SubscriberId $subscriber, AlertCriteria $criteria, int $held, bool $sameHeld, \DateTimeImmutable $now): self
    {
        if ($sameHeld) {
            throw SearchAlertAlreadyExists::forCriteria($criteria->key());
        }

        if ($held >= self::MAX_ALERTS) {
            throw TooManySearchAlerts::atMost(self::MAX_ALERTS);
        }

        return new self($id, $subscriber, $criteria, $now);
    }

    /**
     * @throws NotTheSubscriber N-7
     */
    public function assertCancellableBy(SubscriberId $by): void
    {
        if (!$this->subscriberId->equals($by)) {
            throw NotTheSubscriber::cannotCancel($this->id);
        }
    }

    public function id(): SearchAlertId
    {
        return $this->id;
    }

    public function subscriberId(): SubscriberId
    {
        return $this->subscriberId;
    }

    public function criteria(): AlertCriteria
    {
        return $this->criteria;
    }

    /** `criteria()->key()`, persisted for the unique index (N-4) — the `label_key` precedent. */
    public function criteriaKey(): string
    {
        return $this->criteriaKey;
    }

    public function createdAt(): \DateTimeImmutable
    {
        return $this->createdAt;
    }
}

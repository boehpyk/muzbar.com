<?php

declare(strict_types=1);

namespace App\Domain\Notification\Port;

use App\Domain\Notification\Entity\SearchAlert;
use App\Domain\Notification\Exception\SearchAlertAlreadyExists;
use App\Domain\Notification\Exception\SearchAlertNotFound;
use App\Domain\Notification\ValueObject\SearchAlertId;
use App\Domain\Notification\ValueObject\SubscriberId;

/**
 * The collection of search alerts. An alert is immutable (N-6), so `save()` only ever inserts.
 */
interface SearchAlertRepository
{
    /** Mints the identity for a SearchAlert that does not exist yet (UUIDv7 in the adapter). */
    public function nextIdentity(): SearchAlertId;

    /**
     * @throws SearchAlertNotFound
     */
    public function get(SearchAlertId $id): SearchAlert;

    /**
     * Persists a new alert. N-4's backstop: when the subscriber already holds these criteria (a race
     * past `existsFor()`), nothing is written and this throws — without closing anything a following
     * statement needs (plan D7).
     *
     * @throws SearchAlertAlreadyExists
     */
    public function save(SearchAlert $alert): void;

    /** Deletes the alert (N-7 is the caller's: `assertCancellableBy()` first). An absent id is a no-op. */
    public function remove(SearchAlertId $id): void;

    /** How many alerts the subscriber holds — N-5's fact. */
    public function countFor(SubscriberId $subscriber): int;

    /** Whether the subscriber holds an alert with this `AlertCriteria::key()` — N-4's fact. */
    public function existsFor(SubscriberId $subscriber, string $criteriaKey): bool;

    /**
     * The subscriber's alerts, newest first, in one statement — at most `SearchAlert::MAX_ALERTS`
     * (give or take N-5's accepted overshoot).
     *
     * @return list<SearchAlert>
     */
    public function ownedBy(SubscriberId $subscriber): array;

    /**
     * Every alert, oldest first (`created_at`, then id), in one statement — what a match run walks
     * (ADR-0034 d.8).
     *
     * @return list<SearchAlert>
     */
    public function all(): array;
}

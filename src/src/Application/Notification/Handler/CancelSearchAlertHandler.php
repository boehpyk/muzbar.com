<?php

declare(strict_types=1);

namespace App\Application\Notification\Handler;

use App\Application\Notification\Command\CancelSearchAlert;
use App\Domain\Notification\Exception\InvalidSearchAlertId;
use App\Domain\Notification\Exception\SearchAlertNotFound;
use App\Domain\Notification\Port\SearchAlertRepository;
use App\Domain\Notification\ValueObject\SearchAlertId;
use App\Domain\Notification\ValueObject\SubscriberId;

/**
 * Cancels an alert: a delete, not a state (D6, ADR-0012) — nothing reads a cancelled alert. The rule
 * that can be wrong is *who*, so the aggregate decides it (N-7) before the row goes. A second cancel
 * is `SearchAlertNotFound` (the 404, accepted).
 */
final readonly class CancelSearchAlertHandler
{
    public function __construct(
        private SearchAlertRepository $alerts,
    ) {
    }

    /**
     * @throws SearchAlertNotFound                                    (incl. a malformed id)
     * @throws \App\Domain\Notification\Exception\InvalidSubscriberId
     * @throws \App\Domain\Notification\Exception\NotTheSubscriber    N-7
     */
    public function __invoke(CancelSearchAlert $command): void
    {
        $subscriber = SubscriberId::fromString($command->subscriberId);

        $alert = $this->alerts->get(self::alertId($command->alertId));
        $alert->assertCancellableBy($subscriber);
        $this->alerts->remove($alert->id());
    }

    /** A malformed alert id is an alert that does not exist (a tampered URL): one 404 path. */
    private static function alertId(string $value): SearchAlertId
    {
        try {
            return SearchAlertId::fromString($value);
        } catch (InvalidSearchAlertId $e) {
            throw SearchAlertNotFound::withMalformedId($value, $e);
        }
    }
}

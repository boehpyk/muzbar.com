<?php

declare(strict_types=1);

namespace App\Application\Notification\Handler;

use App\Application\Notification\Command\UnsubscribeFromSearchAlert;
use App\Domain\Notification\Exception\InvalidSearchAlertId;
use App\Domain\Notification\Port\SearchAlertRepository;
use App\Domain\Notification\ValueObject\SearchAlertId;

/**
 * Deletes an alert for the holder of its unsubscribe link (N-7's second door, ADR-0034 d.10).
 * **The caller has verified the link; nothing here checks who** — the way `CancelSearchAlertHandler`
 * trusts the session's subscriber id. Idempotent: an alert already gone is a no-op (a provider may
 * POST twice).
 */
final readonly class UnsubscribeFromSearchAlertHandler
{
    public function __construct(
        private SearchAlertRepository $alerts,
    ) {
    }

    /**
     * @throws InvalidSearchAlertId
     */
    public function __invoke(UnsubscribeFromSearchAlert $command): void
    {
        $this->alerts->remove(SearchAlertId::fromString($command->alertId));
    }
}

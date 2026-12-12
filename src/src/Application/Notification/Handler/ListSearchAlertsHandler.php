<?php

declare(strict_types=1);

namespace App\Application\Notification\Handler;

use App\Application\Notification\Query\ListSearchAlerts;
use App\Domain\Notification\Entity\SearchAlert;
use App\Domain\Notification\Port\SearchAlertRepository;
use App\Domain\Notification\Port\SearchCriteria;
use App\Domain\Notification\ValueObject\SubscriberId;

/**
 * A member's alerts, newest first, each with what Search no longer keeps of it (D9). `dropped` is
 * N-8's one definition — `droppedFrom(keptOf(…))` — derived on every read and never stored; a
 * non-empty list is the Paused marker.
 *
 * One `ownedBy()` statement, then one Search resolution per alert — the same path slice 14 matches
 * with, so "dormant" is never defined twice. No transaction, no lock (ADR-0023 D6): a stale marker
 * for one page view is accepted. Writes nothing.
 */
final readonly class ListSearchAlertsHandler
{
    public function __construct(
        private SearchAlertRepository $alerts,
        private SearchCriteria $search,
    ) {
    }

    /**
     * @return list<array{alert: SearchAlert, dropped: list<array{kind: 'category'|'attribute'|'option'|'price'|'text'|'near', id: ?string}>}>
     *
     * @throws \App\Domain\Notification\Exception\InvalidSubscriberId
     */
    public function __invoke(ListSearchAlerts $query): array
    {
        $rows = [];

        // ponytail: one `keptOf()` per alert, bounded by N-5's cap (≤ 2 statements each); batch
        // Search's schema reads by distinct category if `/alerts` ever shows in the slow log — inside
        // `SearchCriteria`, never as a second definition of dormant here.
        foreach ($this->alerts->ownedBy(SubscriberId::fromString($query->subscriberId)) as $alert) {
            $rows[] = [
                'alert' => $alert,
                'dropped' => $alert->criteria()->droppedFrom($this->search->keptOf($alert->criteria())),
            ];
        }

        return $rows;
    }
}

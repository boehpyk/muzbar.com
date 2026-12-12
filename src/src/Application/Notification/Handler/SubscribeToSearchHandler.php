<?php

declare(strict_types=1);

namespace App\Application\Notification\Handler;

use App\Application\Notification\Command\SubscribeToSearch;
use App\Domain\Notification\Entity\SearchAlert;
use App\Domain\Notification\Port\SearchAlertRepository;
use App\Domain\Notification\ValueObject\AlertCriteria;
use App\Domain\Notification\ValueObject\SubscriberId;
use App\Domain\Shared\Port\Clock;

/**
 * Saves a member's search as an alert (ADR-0033). The aggregate decides N-4 and N-5 on facts read
 * here; one write, no event (D10).
 */
final readonly class SubscribeToSearchHandler
{
    public function __construct(
        private SearchAlertRepository $alerts,
        private Clock $clock,
    ) {
    }

    /**
     * @throws \App\Domain\Notification\Exception\InvalidAlertCriteria     N-2 / N-3
     * @throws \App\Domain\Notification\Exception\InvalidSubscriberId
     * @throws \App\Domain\Notification\Exception\SearchAlertAlreadyExists N-4 (the fact, or the index)
     * @throws \App\Domain\Notification\Exception\TooManySearchAlerts      N-5
     */
    public function __invoke(SubscribeToSearch $command): void
    {
        // Refuses, never drops (D3) — the opposite of `FilterRequest::parse()` on `/browse`, on
        // purpose: a dropped criterion here would broaden every future mail of the alert. The
        // controller parses once before its limiter so a refusal costs no token; parsing again here
        // is pure (the `MessageText::firstMessage()` precedent).
        $criteria = AlertCriteria::fromQuery($command->category, $command->filters, $command->ranges, $command->price, $command->text, $command->near);
        $subscriber = SubscriberId::fromString($command->subscriberId);

        // ponytail: N-5 has no lock — two concurrent new searches at MAX_ALERTS - 1 may both pass the
        // count and make 21 (plan D7, accepted: the only race is a member against themselves). Take a
        // per-subscriber `pg_advisory_xact_lock` around count + insert if an overshoot ever matters.
        // N-4 needs no lock: the unique index backstops it and `save()` throws the same exception.
        $alert = SearchAlert::subscribe(
            $this->alerts->nextIdentity(),
            $subscriber,
            $criteria,
            $this->alerts->countFor($subscriber),
            $this->alerts->existsFor($subscriber, $criteria->key()),
            $this->clock->now(),
        );

        $this->alerts->save($alert);
    }
}

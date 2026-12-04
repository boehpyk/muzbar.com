<?php

declare(strict_types=1);

namespace App\Application\Notification\Handler;

use App\Application\Notification\Command\MatchSearchAlerts;
use App\Application\Notification\Exception\AlertsNotNotified;
use App\Domain\Notification\Port\AlertNotices;
use App\Domain\Notification\Port\SearchAlertRepository;
use App\Domain\Notification\Port\SearchCriteria;
use App\Domain\Notification\Port\Subscribers;
use App\Domain\Notification\ValueObject\ListingId;
use App\Domain\Notification\ValueObject\SellerId;
use App\Domain\Shared\Port\Clock;

/**
 * Tells every member whose alert a newly public listing matches — once (ADR-0034 d.8). Runs in
 * `messenger-worker` (a Messenger handler by a `services.yaml` tag, so no Symfony here).
 *
 * Per alert, cheapest first: N-10 (own listing, no statement) → N-9 (dormant: `droppedFrom(keptOf())`,
 * before Search is asked to match) → S-20 (`matching()`) → N-11 (`once()` claims, then mails).
 *
 * **Failures are isolated, then thrown.** One alert's failure (its claim rolled back) never stops the
 * others; after the loop one `AlertsNotNotified` (ids only) makes Messenger retry — safe, because a
 * member already told is skipped by N-11. No logger here (Application imports no vendor): Messenger
 * logs the retries and the exhausted failure.
 */
final readonly class MatchSearchAlertsHandler
{
    public function __construct(
        private SearchAlertRepository $alerts,
        private SearchCriteria $search,
        private AlertNotices $notices,
        private Subscribers $subscribers,
        private Clock $clock,
    ) {
    }

    /**
     * @throws AlertsNotNotified when any alert failed (after every alert was tried)
     */
    public function __invoke(MatchSearchAlerts $command): void
    {
        $listing = ListingId::fromString($command->listingId);
        $seller = SellerId::fromString($command->sellerId);
        $now = $this->clock->now();
        $failed = [];

        foreach ($this->alerts->all() as $alert) {
            try {
                if ($alert->isOwnListing($seller)) {
                    continue; // N-10
                }

                if ([] !== $alert->criteria()->droppedFrom($this->search->keptOf($alert->criteria()))) {
                    continue; // N-9: never ask Search about the broader surviving query
                }

                $hit = $this->search->matching($alert->criteria(), $listing);

                if (null === $hit) {
                    continue;
                }

                // N-11: claim, THEN mail, inside `once()`'s transaction — ADR-0032 d.6's order. Atomic
                // only because `async` is `doctrine://default`, so the queued mail is an INSERT in the
                // claim's transaction (ADR-0010 2026-12-02 amendment, point 1). If `async` ever leaves
                // PostgreSQL, re-read this: the leftover is then one duplicate mail, never a lost one.
                // Never mail outside the callable.
                $this->notices->once($alert->subscriberId(), $listing, $now, fn () => $this->subscribers->tell($alert, $hit));
            } catch (\Throwable $e) {
                $failed[$alert->id()->toString()] ??= $e;
            }
        }

        if ([] !== $failed) {
            throw AlertsNotNotified::of($listing, array_keys($failed), $failed[array_key_first($failed)]);
        }
    }
}

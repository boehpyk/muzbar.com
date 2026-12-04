<?php

declare(strict_types=1);

namespace App\Infrastructure\Notification\EventListener;

use App\Application\Notification\Command\MatchSearchAlerts;
use App\Domain\Listing\Event\ListingPublished;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\Messenger\MessageBusInterface;

/**
 * `ListingPublished`'s first listener (ADR-0034 d.1): **it only enqueues.** One `MatchSearchAlerts`
 * on the default bus (routed to `async`), and nothing else — no read, no port, no match in the
 * request. A publish costs one more INSERT, whatever the number of alerts; the worker does the rest
 * with Messenger's retries.
 *
 * It sits in Notification's Infrastructure and translates Listing's event into Notification's own
 * command (ADR-0019 amendment): Notification's Domain and Application never see `ListingPublished`.
 *
 * **Catches everything, rethrows nothing.** The publish is committed when this runs (ADR-0021 d.5):
 * an escaping exception would turn a public listing into a 500 for its seller and abort the dispatch
 * loop. The `error` line (ids only) → Sentry is the only signal of the lost match (ADR-0034 d.2:
 * the outbox declined, again).
 *
 * ponytail: no compensating action. If this line ever fires, add `muzbar:notification:match-alerts
 * <listing-id> <seller-id>` (Q9) to re-run a match by hand.
 */
#[AsEventListener(event: ListingPublished::class)]
final readonly class MatchAlertsOnListingPublished
{
    public function __construct(
        private MessageBusInterface $bus,
        private LoggerInterface $logger,
    ) {
    }

    public function __invoke(ListingPublished $event): void
    {
        try {
            $this->bus->dispatch(new MatchSearchAlerts($event->listingId()->toString(), $event->sellerId()->toString()));
        } catch (\Throwable $e) {
            $this->logger->error('Could not enqueue search-alert matching; the listing is public but no alert was matched against it.', [
                'listing_id' => $event->listingId()->toString(),
                'seller_id' => $event->sellerId()->toString(),
                'exception' => $e,
            ]);
        }
    }
}

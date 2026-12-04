<?php

declare(strict_types=1);

namespace App\Infrastructure\Notification\Persistence\Dbal;

use App\Domain\Notification\Port\AlertNotices;
use App\Domain\Notification\ValueObject\ListingId;
use App\Domain\Notification\ValueObject\SubscriberId;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Types\Types;

/**
 * N-11's claim (ADR-0034 d.6): `INSERT … ON CONFLICT (subscriber_id, listing_id) DO NOTHING`, and
 * `$tell` **only when the row is new**, both inside one DBAL `transactional()`.
 *
 * - **DBAL, never an EntityManager flush** — a unique violation in a flush closes the EM for the rest
 *   of the worker's message; `ON CONFLICT` raises nothing, so "already told" is a row count.
 * - **Claim, then mail, one transaction.** `async` is `doctrine://default`, so the mail `$tell` queues
 *   is an `INSERT` into `messenger_messages` on this connection, committing or rolling back with the
 *   claim (ADR-0010 2026-12-02 amendment, point 1; ADR-0032 d.6's order). **If `async` ever leaves
 *   PostgreSQL, re-read this**: the enqueue then precedes the commit, and a failed commit costs one
 *   duplicate mail — benign; mailing first would not be.
 * - **Unmapped** (`schema_filter`): `AlertNoticeSchemaTest` is the table's only shape guard.
 *
 * ponytail: no retention — one row per mail ever sent. Prune rows older than N days if the table ever
 * matters; a pruned row lets a later re-publish mail that member again, which is acceptable.
 */
final readonly class DbalAlertNotices implements AlertNotices
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function once(SubscriberId $subscriber, ListingId $listing, \DateTimeImmutable $at, callable $tell): bool
    {
        return $this->connection->transactional(static function (Connection $connection) use ($subscriber, $listing, $at, $tell): bool {
            $claimed = $connection->executeStatement(
                'INSERT INTO notification_alert_notice (subscriber_id, listing_id, noticed_at) VALUES (:subscriber, :listing, :at)
                ON CONFLICT (subscriber_id, listing_id) DO NOTHING',
                ['subscriber' => $subscriber->toString(), 'listing' => $listing->toString(), 'at' => $at],
                ['at' => Types::DATETIMETZ_IMMUTABLE],
            );

            if (1 !== (int) $claimed) {
                return false;
            }

            $tell();

            return true;
        });
    }
}

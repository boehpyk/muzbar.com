<?php

declare(strict_types=1);

namespace App\Infrastructure\Notification\Integration;

use App\Domain\Identity\Port\PersonalDataHolder;
use App\Domain\Identity\ValueObject\UserId;
use Doctrine\DBAL\Connection;

/** What Notification keeps about a person (ADR-0044): their search alerts and what they were told about. */
final readonly class NotificationPersonalData implements PersonalDataHolder
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function eraseAllOf(UserId $person): void
    {
        // Alerts first: with none left, a worker matching right now has nothing to write a new notice for.
        foreach (['notification_search_alert', 'notification_alert_notice'] as $table) {
            $this->connection->executeStatement('DELETE FROM '.$table.' WHERE subscriber_id = :person', ['person' => $person->toString()]);
        }
    }
}

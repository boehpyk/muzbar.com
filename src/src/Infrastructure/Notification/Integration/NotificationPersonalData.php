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
        // Alerts first: a match that starts now finds none, so it writes no new notice. One already running
        // has loaded them and still can (ADR-0044, residuals). Literal table names: a test scans for them.
        $p = ['person' => $person->toString()];
        $this->connection->executeStatement('DELETE FROM notification_search_alert WHERE subscriber_id = :person', $p);
        $this->connection->executeStatement('DELETE FROM notification_alert_notice WHERE subscriber_id = :person', $p);
    }
}

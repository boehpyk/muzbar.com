<?php

declare(strict_types=1);

namespace App\Application\Notification\Query;

/** The query "my search alerts" — `$subscriberId` from the session only. */
final readonly class ListSearchAlerts
{
    public function __construct(
        public string $subscriberId,
    ) {
    }
}

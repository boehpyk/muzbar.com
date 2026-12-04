<?php

declare(strict_types=1);

namespace App\Application\Notification\Command;

/**
 * "Stop emails for this search", from the alert mail's unsubscribe link — N-7's second door: the
 * caller has verified the link's signature (ADR-0034 d.10).
 */
final readonly class UnsubscribeFromSearchAlert
{
    public function __construct(
        public string $alertId,
    ) {
    }
}

<?php

declare(strict_types=1);

namespace App\Application\Notification\Command;

/**
 * The intent "cancel this alert of mine". `$subscriberId` is who is cancelling (from the session),
 * checked against the alert's subscriber (N-7).
 */
final readonly class CancelSearchAlert
{
    public function __construct(
        public string $alertId,
        public string $subscriberId,
    ) {
    }
}

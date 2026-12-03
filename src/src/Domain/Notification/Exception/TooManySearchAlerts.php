<?php

declare(strict_types=1);

namespace App\Domain\Notification\Exception;

/** N-5: the subscriber already holds `SearchAlert::MAX_ALERTS` alerts. */
final class TooManySearchAlerts extends \DomainException
{
    public static function atMost(int $max): self
    {
        return new self(\sprintf('A subscriber may hold at most %d search alerts.', $max));
    }
}

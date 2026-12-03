<?php

declare(strict_types=1);

namespace App\Domain\Notification\Exception;

/**
 * N-4: the subscriber already holds an alert for these criteria (by `AlertCriteria::key()`). Raised by
 * `SearchAlert::subscribe()` on the fact, and by the repository's `save()` when the unique index
 * catches a race past it. Not an error to the member: "you already have this alert".
 */
final class SearchAlertAlreadyExists extends \DomainException
{
    public static function forCriteria(string $criteriaKey): self
    {
        return new self(\sprintf('The subscriber already holds an alert for criteria "%s".', $criteriaKey));
    }
}

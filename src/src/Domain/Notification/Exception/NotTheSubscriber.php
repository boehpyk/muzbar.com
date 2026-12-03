<?php

declare(strict_types=1);

namespace App\Domain\Notification\Exception;

use App\Domain\Notification\ValueObject\SearchAlertId;

/**
 * N-7: only an alert's subscriber may cancel it. The HTTP layer answers it with the same 404 as
 * `SearchAlertNotFound` — a 403 would confirm that someone else's alert exists.
 */
final class NotTheSubscriber extends \DomainException
{
    public static function cannotCancel(SearchAlertId $id): self
    {
        return new self(\sprintf('Only its subscriber may cancel search alert "%s".', $id->toString()));
    }
}

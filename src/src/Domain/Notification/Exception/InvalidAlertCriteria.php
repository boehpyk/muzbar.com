<?php

declare(strict_types=1);

namespace App\Domain\Notification\Exception;

/**
 * N-2 / N-3: the criteria are malformed or empty. One fixed sentence, and **no part of the input**:
 * a refused criterion is attacker-controlled text, and an exception message ends up in logs.
 */
final class InvalidAlertCriteria extends \DomainException
{
    public static function refused(): self
    {
        return new self('These search criteria are malformed or empty and cannot be saved as an alert.');
    }
}

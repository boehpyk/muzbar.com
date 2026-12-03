<?php

declare(strict_types=1);

namespace App\Domain\Notification\Exception;

final class InvalidSearchAlertId extends \DomainException
{
    public static function malformed(string $value): self
    {
        return new self(\sprintf('"%s" is not a valid search alert id.', $value));
    }
}

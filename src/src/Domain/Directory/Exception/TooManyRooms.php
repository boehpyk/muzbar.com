<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/** D-15: the place already holds `ServiceProvider::MAX_ROOMS` rooms. Shown as is. */
final class TooManyRooms extends \DomainException
{
    public static function atMost(int $max): self
    {
        return new self(\sprintf('This place already has %d rooms — the most one place can hold.', $max));
    }
}

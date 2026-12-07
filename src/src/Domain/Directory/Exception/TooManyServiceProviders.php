<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/** D-11: the owner already holds `ServiceProvider::MAX_PLACES` places. Shown as is. */
final class TooManyServiceProviders extends \DomainException
{
    public static function atMost(int $max): self
    {
        return new self(\sprintf('You already have %d places — the most one account can hold.', $max));
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/** A room's capacity. A fixed message, shown to the owner as it is; the input is never echoed. */
final class InvalidRoomCapacity extends \DomainException
{
    public static function create(): self
    {
        return new self('Enter how many people fit, from 1 to 999.');
    }
}

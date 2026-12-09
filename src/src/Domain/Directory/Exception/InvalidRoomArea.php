<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/** A room's size. A fixed message, shown to the owner as it is; the input is never echoed. */
final class InvalidRoomArea extends \DomainException
{
    public static function create(): self
    {
        return new self('Enter the size in whole square metres, from 1 to 9999.');
    }
}

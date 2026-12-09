<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/** D-16: another room of the place has the same name (by `RoomName::key()`). Fixed message. */
final class RoomNameTaken extends \DomainException
{
    public static function create(): self
    {
        return new self('This place already has a room with that name.');
    }
}

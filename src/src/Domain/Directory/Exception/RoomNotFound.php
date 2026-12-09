<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/**
 * No such room in this place — or a room id that is not even well-formed (a tampered URL), or one
 * another tab removed: the same fact, the same exception, the same 404. Fixed message.
 */
final class RoomNotFound extends \DomainException
{
    public static function create(?\Throwable $previous = null): self
    {
        return new self('No such room.', 0, $previous);
    }
}

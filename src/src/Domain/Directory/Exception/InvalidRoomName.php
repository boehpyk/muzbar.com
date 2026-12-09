<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/** A room's name. Fixed messages, shown to the owner as they are; the input is never echoed. */
final class InvalidRoomName extends \DomainException
{
    public static function length(): self
    {
        return new self('Enter a room name of 1–60 characters.');
    }

    public static function containsControlCharacters(): self
    {
        return new self('The room name contains characters that aren\'t allowed.');
    }
}

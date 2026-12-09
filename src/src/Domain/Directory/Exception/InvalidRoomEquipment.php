<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/** A room's equipment. Fixed messages, shown to the owner as they are; the input is never echoed. */
final class InvalidRoomEquipment extends \DomainException
{
    public static function tooLong(): self
    {
        return new self('Keep the equipment list under 2,000 characters.');
    }

    public static function containsControlCharacters(): self
    {
        return new self('The equipment list contains characters that aren\'t allowed.');
    }
}

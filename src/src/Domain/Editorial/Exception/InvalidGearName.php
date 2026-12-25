<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

/** G-1. One message for every cause; the input is never echoed. */
final class InvalidGearName extends \DomainException
{
    public static function create(): self
    {
        return new self('Enter a name of 1–100 characters, on one line, with at least one letter or digit.');
    }
}

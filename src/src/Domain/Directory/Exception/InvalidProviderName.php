<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/** D-3. Fixed messages, shown to the owner as they are; the input is never echoed. */
final class InvalidProviderName extends \DomainException
{
    public static function length(): self
    {
        return new self('Enter a name of 2–100 characters.');
    }

    public static function containsControlCharacters(): self
    {
        return new self('The name contains characters that aren\'t allowed.');
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/** D-4. Fixed messages, shown to the owner as they are; the input is never echoed. */
final class InvalidProviderDescription extends \DomainException
{
    public static function tooLong(): self
    {
        return new self('Keep the description under 5,000 characters.');
    }

    public static function containsControlCharacters(): self
    {
        return new self('The description contains characters that aren\'t allowed.');
    }
}

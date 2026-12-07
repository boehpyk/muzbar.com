<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/** The message is fixed and shown to the owner as is; it never echoes the input. */
final class InvalidWebsiteUrl extends \DomainException
{
    public static function create(): self
    {
        return new self('Enter a web address starting with https:// — e.g. https://example.com.');
    }
}

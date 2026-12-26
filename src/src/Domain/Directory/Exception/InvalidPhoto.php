<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/**
 * A picture that cannot be a place's photo. Fixed messages, shown to the owner as they are
 * (`malformed()` apart: no upload can cause it). The input is never echoed.
 *
 * **Copied, not shared** — its twin is Listing's `InvalidPhoto`.
 */
final class InvalidPhoto extends \DomainException
{
    /** Another type, animated, or unreadable. */
    public static function unusable(): self
    {
        return new self('Use a JPEG, PNG or WebP photo. Animated pictures are not supported.');
    }

    public static function tooLarge(): self
    {
        return new self('The photo is too large. Use a file of at most 10 MB.');
    }

    public static function tooManyPixels(): self
    {
        return new self('The photo has too many pixels. Use one of at most 25 megapixels.');
    }

    /** A key, width or height that is not one — a broken row or a bug. */
    public static function malformed(): self
    {
        return new self('Not a valid photo.');
    }
}

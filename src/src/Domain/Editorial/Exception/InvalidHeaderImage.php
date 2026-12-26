<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

/**
 * A picture that cannot be an article's header image. Fixed messages, shown to the admin as they are
 * (`malformed()` apart: no form can cause it). The input is never echoed.
 *
 * `missing()`, `unusable()`, `tooLarge()` and `tooManyPixels()` also refuse a picture for the article's
 * text: the rules are the same, and a second copy of the sentences would be worse than the name.
 */
final class InvalidHeaderImage extends \DomainException
{
    /** No file was sent, and there is none to keep: the article has no picture, or it is one for its text. */
    public static function missing(): self
    {
        return new self('Choose a picture.');
    }

    /** Another request replaced or removed the picture being re-described. */
    public static function changedMeanwhile(): self
    {
        return new self('The picture was changed or removed in the meantime. Check it and try again.');
    }

    /** Another type, animated, or unreadable. */
    public static function unusable(): self
    {
        return new self('Use a JPEG, PNG or WebP picture. Animated pictures are not supported.');
    }

    public static function tooLarge(): self
    {
        return new self('The picture is too large. Use a file of at most 10 MB.');
    }

    public static function tooManyPixels(): self
    {
        return new self('The picture has too many pixels. Use one of at most 25 megapixels.');
    }

    /** E-14: a key, width or height that is not one — a broken row or a bug, never an upload. */
    public static function malformed(): self
    {
        return new self('Not a valid header image.');
    }
}

<?php

declare(strict_types=1);

namespace App\Infrastructure\Media;

/**
 * M-1: the uploaded file is refused and nothing was stored. The uploader's mistake, never a fault of
 * ours: each context's adapter turns `reason` into its own words.
 */
final class UnusableUpload extends \RuntimeException
{
    /** @param 'unusable'|'too_large'|'too_many_pixels' $reason */
    private function __construct(
        public readonly string $reason,
    ) {
        parent::__construct('Upload refused: '.$reason);
    }

    /** Another type, animated, or unreadable. */
    public static function unusable(): self
    {
        return new self('unusable');
    }

    public static function tooLarge(): self
    {
        return new self('too_large');
    }

    public static function tooManyPixels(): self
    {
        return new self('too_many_pixels');
    }
}

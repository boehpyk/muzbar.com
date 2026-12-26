<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/**
 * The place has no photo with that key: removed in another tab, or a tampered URL. Fixed message, shown
 * as is. **Copied, not shared** — its twin is Listing's `PhotoNotFound`.
 */
final class PhotoNotFound extends \DomainException
{
    public static function create(): self
    {
        return new self('That photo is no longer there.');
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/** D-7: an unknown kind (a tampered radio). Fixed message, shown as is; the input is never echoed. */
final class InvalidProviderKind extends \DomainException
{
    public static function create(): self
    {
        return new self('Choose studio, rehearsal space or shop.');
    }
}

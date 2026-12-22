<?php

declare(strict_types=1);

namespace App\Domain\Identity\Exception;

/** The typed address is not the account's. Never carries either address. */
final class ErasureNotConfirmed extends \DomainException
{
    public static function create(): self
    {
        return new self("Type the account's email to confirm.");
    }
}

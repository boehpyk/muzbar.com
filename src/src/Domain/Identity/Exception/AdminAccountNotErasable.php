<?php

declare(strict_types=1);

namespace App\Domain\Identity\Exception;

/** I-31. The message is shown to the admin as it is. */
final class AdminAccountNotErasable extends \DomainException
{
    public static function create(): self
    {
        return new self('An admin account cannot be deleted here. Revoke the role on the console first.');
    }
}

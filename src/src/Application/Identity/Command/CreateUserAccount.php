<?php

declare(strict_types=1);

namespace App\Application\Identity\Command;

/**
 * The admin's intent "create an account for this email" (ADR-0043). Email only: the admin never
 * knows a member's password, so there is no password here — contrast `RegisterUser`.
 *
 * A primitive, like every command: the handler builds the `Email`, so the rules hold whatever the
 * adapter.
 */
final readonly class CreateUserAccount
{
    public function __construct(
        public string $email,
    ) {
    }
}

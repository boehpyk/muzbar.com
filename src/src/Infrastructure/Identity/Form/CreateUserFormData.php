<?php

declare(strict_types=1);

namespace App\Infrastructure\Identity\Form;

/**
 * What the admin may submit to `/admin/users/new` (ADR-0043): an email and nothing else — no password
 * (the admin never knows one), no roles (roles stay on the console). No constraints: the `Email` value
 * object is the only parser and its message is the contract (AC-6).
 */
final class CreateUserFormData
{
    public ?string $email = null;
}

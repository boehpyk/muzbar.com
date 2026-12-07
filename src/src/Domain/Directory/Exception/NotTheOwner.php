<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/**
 * D-2: only a place's owner may revise, publish or withdraw it. The HTTP layer answers it with the
 * same 404 as `ServiceProviderNotFound` — a 403 would confirm that someone else's draft exists, and
 * `AccessDenied` would overwrite the stashed target path (ADR-0036 decision 11). Fixed message.
 */
final class NotTheOwner extends \DomainException
{
    public static function create(): self
    {
        return new self('Only its owner may change this place.');
    }
}

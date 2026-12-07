<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/**
 * No such place — or an id that is not even well-formed (a tampered URL): the same fact, the same
 * exception. Fixed message: the id is never echoed.
 */
final class ServiceProviderNotFound extends \DomainException
{
    public static function create(?\Throwable $previous = null): self
    {
        return new self('No such place.', 0, $previous);
    }
}

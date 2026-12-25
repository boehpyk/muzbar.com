<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

/** No such gear brand or model, or an id that is not even well-formed. The id is never echoed. */
final class GearNotFound extends \DomainException
{
    public static function create(?\Throwable $previous = null): self
    {
        return new self('No such brand or model in the gear list.', 0, $previous);
    }
}

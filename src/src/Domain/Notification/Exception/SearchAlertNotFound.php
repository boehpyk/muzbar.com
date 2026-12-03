<?php

declare(strict_types=1);

namespace App\Domain\Notification\Exception;

use App\Domain\Notification\ValueObject\SearchAlertId;

final class SearchAlertNotFound extends \DomainException
{
    public static function withId(SearchAlertId $id): self
    {
        return new self(\sprintf('No search alert found with id "%s".', $id->toString()));
    }

    /** For an id that is not even well-formed (a tampered URL): the same fact, the same exception. */
    public static function withMalformedId(string $id, ?\Throwable $previous = null): self
    {
        return new self(\sprintf('No search alert found with id "%s".', $id), 0, $previous);
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Notification\ValueObject;

use App\Domain\Notification\Exception\InvalidSearchAlertId;
use App\Domain\Shared\ValueObject\UuidIdShape;

/**
 * The identity of a `SearchAlert`, minted by `SearchAlertRepository::nextIdentity()`.
 *
 * The shape (format, no `generate()`, why a trait) is documented once, on {@see UuidIdShape}.
 */
final readonly class SearchAlertId
{
    use UuidIdShape;

    private static function malformed(string $value): InvalidSearchAlertId
    {
        return InvalidSearchAlertId::malformed($value);
    }
}

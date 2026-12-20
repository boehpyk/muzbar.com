<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

/** A fixed message: the input is never echoed (an exception message reaches logs). */
final class InvalidArticleId extends \DomainException
{
    public static function malformed(): self
    {
        return new self('Not a valid article id.');
    }
}

<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

/** E-1: an unknown kind (a tampered radio). Fixed message, shown as is; the input is never echoed. */
final class InvalidArticleKind extends \DomainException
{
    public static function create(): self
    {
        return new self('Choose news, article, brand or model.');
    }
}

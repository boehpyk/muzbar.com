<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Exception;

/** E-4. Fixed messages, shown to the admin as they are; the input is never echoed. */
final class InvalidArticleText extends \DomainException
{
    public static function blank(): self
    {
        return new self('Write the article text.');
    }

    public static function containsControlCharacters(): self
    {
        return new self('The text contains characters that aren\'t allowed.');
    }
}

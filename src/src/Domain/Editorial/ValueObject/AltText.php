<?php

declare(strict_types=1);

namespace App\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\InvalidAltText;

/**
 * What a picture shows, for someone who cannot see it: an article's header image (also the page's
 * `og:image:alt`), or a picture uploaded for its text. E-16:
 * 1–200 characters after trimming ASCII spaces (`mb_strlen`), **one line**, no control characters,
 * valid UTF-8.
 *
 * {@see ArticleLede}'s rule at another bound; the same reasons for `trim(' ')` and `\p{Cc}`.
 */
final readonly class AltText
{
    public const int MAX_LENGTH = 200;

    private function __construct(
        private string $value,
    ) {
    }

    /**
     * @throws InvalidAltText
     */
    public static function fromString(string $raw): self
    {
        $trimmed = trim($raw, ' ');

        if ('' === $trimmed) {
            throw InvalidAltText::blank();
        }

        if (mb_strlen($trimmed) > self::MAX_LENGTH) {
            throw InvalidAltText::tooLong();
        }

        // `false` (invalid UTF-8) is refused too.
        if (0 !== preg_match('/\p{Cc}/u', $trimmed)) {
            throw InvalidAltText::containsControlCharacters();
        }

        return new self($trimmed);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function toString(): string
    {
        return $this->value;
    }
}

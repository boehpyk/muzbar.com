<?php

declare(strict_types=1);

namespace App\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\InvalidArticleLede;

/**
 * The one paragraph under the title, also the page's `<meta name="description">` and
 * `og:description`. E-3: 1–300 characters after trimming ASCII spaces (`mb_strlen`), **one line** —
 * a line break is a control character and is refused like any other — valid UTF-8.
 *
 * {@see ArticleTitle}'s rule at another bound; the same reasons for `trim(' ')` and `\p{Cc}`.
 */
final readonly class ArticleLede
{
    /** Also the width of the `lede` column. */
    public const int MAX_LENGTH = 300;

    private function __construct(
        private string $value,
    ) {
    }

    /**
     * @throws InvalidArticleLede
     */
    public static function fromString(string $raw): self
    {
        $trimmed = trim($raw, ' ');

        if ('' === $trimmed) {
            throw InvalidArticleLede::blank();
        }

        if (mb_strlen($trimmed) > self::MAX_LENGTH) {
            throw InvalidArticleLede::tooLong();
        }

        if (0 !== preg_match('/\p{Cc}/u', $trimmed)) {
            throw InvalidArticleLede::containsControlCharacters();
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

<?php

declare(strict_types=1);

namespace App\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\InvalidArticleTitle;

/**
 * An article's headline — its `<h1>`, `<title>` and `og:title`. E-2: 1–150 characters after
 * trimming ASCII spaces, counted with `mb_strlen` (150 Cyrillic letters are 150), one line, valid
 * UTF-8.
 *
 * Trim is `trim(' ')`, never `trim()`: PHP's default list strips "\0", so "Title\0" would be
 * laundered into a valid title instead of refused. `\p{Cc}` under `/u` refuses every control
 * character and, because `preg_match` returns false on invalid UTF-8, invalid UTF-8 too — both
 * matter at rest (pdo_pgsql truncates at NUL; invalid UTF-8 is SQLSTATE 22021).
 * `Directory\ValueObject\ProviderName` is the same rule at other bounds — copied, not shared.
 */
final readonly class ArticleTitle
{
    /** Also the width of the `title` column. */
    public const int MAX_LENGTH = 150;

    private function __construct(
        private string $value,
    ) {
    }

    /**
     * @throws InvalidArticleTitle
     */
    public static function fromString(string $raw): self
    {
        $trimmed = trim($raw, ' ');

        if ('' === $trimmed) {
            throw InvalidArticleTitle::blank();
        }

        if (mb_strlen($trimmed) > self::MAX_LENGTH) {
            throw InvalidArticleTitle::tooLong();
        }

        if (0 !== preg_match('/\p{Cc}/u', $trimmed)) {
            throw InvalidArticleTitle::containsControlCharacters();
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

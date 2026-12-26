<?php

declare(strict_types=1);

namespace App\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\InvalidArticleText;

/**
 * The article's body as **Markdown source**, stored as written (minus surrounding whitespace). E-4:
 * non-empty after trimming `" \t\n\r"`; of the control characters only `\t`, `\n` and `\r` are kept;
 * valid UTF-8; **no length cap** (owner — `post_max_size` bounds it in practice).
 *
 * This class judges only whether the source is well-formed. Whether the HTML it becomes is safe to
 * show (no raw HTML, no unsafe link, no image but our own body pictures: any other is its alt text —
 * E-13) is a presentation rule, owned and tested in Infrastructure (`ArticleMarkdown`, ADR-0041
 * decision 6): a `<script>` in here is accepted, and stripped on render. Nor does it know which
 * pictures it names.
 *
 * Trim is an explicit list, never `trim()`'s default (which also strips "\0" and "\x0B" and would
 * launder them), and it runs **before** the emptiness check, so `" \n\t "` is blank.
 */
final readonly class ArticleText
{
    private function __construct(
        private string $value,
    ) {
    }

    /**
     * @throws InvalidArticleText
     */
    public static function fromString(string $raw): self
    {
        $trimmed = trim($raw, " \t\n\r");

        if ('' === $trimmed) {
            throw InvalidArticleText::blank();
        }

        if (0 !== preg_match('/[^\P{Cc}\t\n\r]/u', $trimmed)) {
            throw InvalidArticleText::containsControlCharacters();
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

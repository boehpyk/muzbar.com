<?php

declare(strict_types=1);

namespace App\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\InvalidArticleSlug;

/**
 * The URL key of an article within its kind (`/news/fender-opens-a-gothenburg-store`). E-5:
 * `^[a-z0-9]+(-[a-z0-9]+)*$`, 1–100 characters, stored trimmed and lower-cased.
 *
 * COPIED FROM `Catalog\ValueObject\CategorySlug`, NEVER IMPORTED (ADR-0019 d.2: a context never
 * uses another's value object). Three deliberate differences from the twin:
 * - `MAX_LENGTH` is 100, not 64 — an article title is longer than a category name;
 * - trim is `trim(' ')`, never `trim()`'s default list, which strips "\0" and so would launder
 *   `"abc\0"` into `abc` instead of refusing it;
 * - the regex carries `/D`, so `$` does not match before a trailing "\n" (`"abc\n"` is refused).
 *
 * The Domain **validates** slugs; it never **derives** one — transliteration needs a vendor, so
 * `ArticleSlugDeriver` lives in Infrastructure (ADR-0041 decision 4). Uniqueness per kind (E-6) is a
 * handler pre-check plus a unique index; the freeze at first publish (E-10) is `Article::revise()`'s.
 */
final readonly class ArticleSlug
{
    /** Also the width of the `slug` column. */
    public const int MAX_LENGTH = 100;

    private const string FORMAT = '/^[a-z0-9]+(?:-[a-z0-9]+)*$/D';

    private function __construct(
        private string $value,
    ) {
    }

    /**
     * @throws InvalidArticleSlug
     */
    public static function fromString(string $raw): self
    {
        // `strtolower`, not `mb_strtolower`: anything outside ASCII is refused by the format below
        // anyway, and lower-casing it first would only change which bytes get refused.
        $normalised = strtolower(trim($raw, ' '));

        if (1 !== preg_match(self::FORMAT, $normalised)) {
            throw InvalidArticleSlug::malformed();
        }

        // The format guarantees ASCII, so `strlen` counts characters here.
        if (\strlen($normalised) > self::MAX_LENGTH) {
            throw InvalidArticleSlug::tooLong();
        }

        return new self($normalised);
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

<?php

declare(strict_types=1);

namespace App\Domain\Editorial\ValueObject;

/**
 * What is left of a gear name after ignoring case, spaces and punctuation (G-2); `+` and `#` stay
 * (`microKORG XL` is not `microKORG XL+`), and so do accents. Two names are the same when their keys
 * are equal. **The only definition** — never repeated in SQL (ADR-0045).
 *
 * Not Catalog's `AttributeLabel::key()`, which only lower-cases and keeps `Hughes & Kettner` apart
 * from `Hughes&Kettner`. Both use `MB_CASE_LOWER_SIMPLE`: `mb_strtolower` lower-cases a letter by its
 * neighbours (Greek final sigma), so one letter could get two keys.
 *
 * **Persisted** (`match_key`), so changing the rule needs a backfill migration in the same PR;
 * `MatchKeyTest` pins literals.
 */
final readonly class MatchKey
{
    private function __construct(
        private string $value,
    ) {
    }

    /** Null when the name holds no letter or digit, or is not UTF-8: no key, so it matches nothing. */
    public static function of(string $name): ?self
    {
        // Composed first: a decomposed "ö" (macOS) is "o" plus a mark, and the fold would drop the mark.
        // False on invalid UTF-8.
        $composed = \Normalizer::normalize($name, \Normalizer::FORM_C);
        $lower = \is_string($composed) ? mb_convert_case($composed, \MB_CASE_LOWER_SIMPLE, 'UTF-8') : '';
        $key = (string) preg_replace('/[^\p{L}\p{N}+#]+/u', '', $lower);

        return 1 === preg_match('/[\p{L}\p{N}]/u', $key) ? new self($key) : null;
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

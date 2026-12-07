<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidProviderDescription;

/**
 * The business's free text about its place. D-4: 0–5000 characters after trimming, so an empty
 * description is `""`, never null. A paragraph: tabs and line breaks are kept inside it; every other
 * control character and invalid UTF-8 are refused ({@see ProviderName}'s reasons).
 *
 * Trim is an explicit list — `" \t\n\r"` — never `trim()`'s default, which also strips "\0" and
 * "\x0B" and would launder them.
 */
final readonly class ProviderDescription
{
    /** Also the width of the `description` column. */
    public const int MAX_LENGTH = 5000;

    private function __construct(
        private string $value,
    ) {
    }

    /**
     * @throws InvalidProviderDescription
     */
    public static function fromString(string $raw): self
    {
        $trimmed = trim($raw, " \t\n\r");

        if (mb_strlen($trimmed) > self::MAX_LENGTH) {
            throw InvalidProviderDescription::tooLong();
        }

        if (0 !== preg_match('/[^\P{Cc}\t\n\r]/u', $trimmed)) {
            throw InvalidProviderDescription::containsControlCharacters();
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

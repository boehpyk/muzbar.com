<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidProviderName;

/**
 * What the business calls its place ("Sound Garage"). D-3: 2–100 characters after trimming ASCII
 * spaces, counted with `mb_strlen` (100 Cyrillic letters are 100), one line, valid UTF-8.
 *
 * Trim is `trim(' ')`, never `trim()`: PHP's default list strips "\0", so "Sound Garage\0" would be
 * laundered into a valid name instead of refused. `\p{Cc}` under `/u` refuses every control
 * character and, because `preg_match` returns false on invalid UTF-8, invalid UTF-8 too — both
 * matter at rest (pdo_pgsql truncates at NUL; invalid UTF-8 is SQLSTATE 22021).
 */
final readonly class ProviderName
{
    public const int MIN_LENGTH = 2;

    /** Also the width of the `name` column. */
    public const int MAX_LENGTH = 100;

    private function __construct(
        private string $value,
    ) {
    }

    /**
     * @throws InvalidProviderName
     */
    public static function fromString(string $raw): self
    {
        $trimmed = trim($raw, ' ');
        $length = mb_strlen($trimmed);

        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH) {
            throw InvalidProviderName::length();
        }

        if (0 !== preg_match('/\p{Cc}/u', $trimmed)) {
            throw InvalidProviderName::containsControlCharacters();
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

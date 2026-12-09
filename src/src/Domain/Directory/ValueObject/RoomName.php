<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidRoomName;

/**
 * What the place calls one of its rooms ("Live room", "Booth"). 1–60 characters after trimming
 * ASCII spaces, counted with `mb_strlen`, one line, valid UTF-8 — {@see ProviderName}'s rules and
 * reasons (explicit `trim(' ')`, so "Live room\0" is refused, not laundered).
 *
 * `key()` is the one definition of "the same name" for D-16 (unique per place, case-insensitive).
 * It folds with `MB_CASE_LOWER_SIMPLE`, which maps one code point to one: full case mapping turns
 * "İ" into two, so a 60-character name would yield a longer key (`AttributeLabel::key()`'s lesson).
 */
final readonly class RoomName
{
    public const int MAX_LENGTH = 60;

    private function __construct(
        private string $value,
    ) {
    }

    /**
     * @throws InvalidRoomName
     */
    public static function fromString(string $raw): self
    {
        $trimmed = trim($raw, ' ');
        $length = mb_strlen($trimmed);

        if ($length < 1 || $length > self::MAX_LENGTH) {
            throw InvalidRoomName::length();
        }

        if (0 !== preg_match('/\p{Cc}/u', $trimmed)) {
            throw InvalidRoomName::containsControlCharacters();
        }

        return new self($trimmed);
    }

    /** D-16's comparison: two names with the same key are the same name. */
    public function key(): string
    {
        return mb_convert_case($this->value, \MB_CASE_LOWER_SIMPLE);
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

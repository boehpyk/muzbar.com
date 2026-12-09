<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidRoomEquipment;

/**
 * What a room has in it — one free text, one item per line by convention (ADR-0037 decision 5).
 * 0–2 000 characters after trimming, so "no equipment listed" is `""`, never null.
 * {@see ProviderDescription}'s rule, copied with a smaller bound: tabs and line breaks are kept
 * inside; every other control character and invalid UTF-8 are refused.
 *
 * Trim is an explicit list — `" \t\n\r"` — never `trim()`'s default, which would launder "\0".
 */
final readonly class RoomEquipment
{
    public const int MAX_LENGTH = 2000;

    private function __construct(
        private string $value,
    ) {
    }

    /**
     * @throws InvalidRoomEquipment
     */
    public static function fromString(string $raw): self
    {
        $trimmed = trim($raw, " \t\n\r");

        if (mb_strlen($trimmed) > self::MAX_LENGTH) {
            throw InvalidRoomEquipment::tooLong();
        }

        // Under `/u`, `preg_match` returns false on invalid UTF-8 — not 0, so refused too.
        if (0 !== preg_match('/[^\P{Cc}\t\n\r]/u', $trimmed)) {
            throw InvalidRoomEquipment::containsControlCharacters();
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

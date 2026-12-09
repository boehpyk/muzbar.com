<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidRoomCapacity;

/**
 * How many people fit in a room, 1–999. Optional on the room — the aggregate holds
 * `?RoomCapacity`; blank is the handler's call, never this type's.
 *
 * Parsed from the raw form string here, the only parser (no numeric form transformer — `GeoPoint`'s
 * lesson): an ASCII-digit whitelist without `/u`, so "٥" is refused by construction, and with `/D`,
 * so "5\n" is refused rather than matched before its newline. `trim(' ')` only: "5\0" is refused.
 */
final readonly class RoomCapacity
{
    public const int MAX = 999;

    private function __construct(
        private int $value,
    ) {
    }

    /**
     * @throws InvalidRoomCapacity
     */
    public static function fromInput(string $raw): self
    {
        $trimmed = trim($raw, ' ');

        if (1 !== preg_match('/^[0-9]{1,3}$/D', $trimmed)) {
            throw InvalidRoomCapacity::create();
        }

        return self::fromInt((int) $trimmed);
    }

    /**
     * @throws InvalidRoomCapacity
     */
    public static function fromInt(int $value): self
    {
        if ($value < 1 || $value > self::MAX) {
            throw InvalidRoomCapacity::create();
        }

        return new self($value);
    }

    public function toInt(): int
    {
        return $this->value;
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }
}

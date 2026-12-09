<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidRoomArea;

/**
 * A room's size in whole square metres, 1–9 999. Optional on the room — the aggregate holds
 * `?RoomArea`; blank is the handler's call, never this type's.
 *
 * Parsed from the raw form string here, the only parser (no numeric form transformer — `GeoPoint`'s
 * lesson): an ASCII-digit whitelist without `/u`, so "٢٥" is refused by construction, and with `/D`,
 * so "25\n" is refused rather than matched before its newline. `trim(' ')` only: "25\0" is refused.
 */
final readonly class RoomArea
{
    public const int MAX = 9999;

    private function __construct(
        private int $value,
    ) {
    }

    /**
     * @throws InvalidRoomArea
     */
    public static function fromInput(string $raw): self
    {
        $trimmed = trim($raw, ' ');

        if (1 !== preg_match('/^[0-9]{1,4}$/D', $trimmed)) {
            throw InvalidRoomArea::create();
        }

        return self::fromInt((int) $trimmed);
    }

    /**
     * @throws InvalidRoomArea
     */
    public static function fromInt(int $value): self
    {
        if ($value < 1 || $value > self::MAX) {
            throw InvalidRoomArea::create();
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

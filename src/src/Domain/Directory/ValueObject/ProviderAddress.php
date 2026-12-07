<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidProviderAddress;

/**
 * The street address as the owner writes it ("Första Långgatan 12, Göteborg"). D-5: 3–200
 * characters after trimming ASCII spaces, one line, valid UTF-8 — {@see ProviderName}'s rules and
 * reasons. Shown, never parsed or geocoded: where the place is, for a machine, is its `GeoPoint`.
 */
final readonly class ProviderAddress
{
    public const int MIN_LENGTH = 3;

    /** Also the width of the `address` column. */
    public const int MAX_LENGTH = 200;

    private function __construct(
        private string $value,
    ) {
    }

    /**
     * @throws InvalidProviderAddress
     */
    public static function fromString(string $raw): self
    {
        $trimmed = trim($raw, ' ');
        $length = mb_strlen($trimmed);

        if ($length < self::MIN_LENGTH || $length > self::MAX_LENGTH || 0 !== preg_match('/\p{Cc}/u', $trimmed)) {
            throw InvalidProviderAddress::create();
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

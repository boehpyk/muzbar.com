<?php

declare(strict_types=1);

namespace App\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\InvalidGearName;

/**
 * The name of a gear brand or model. G-1: 1–100 characters after trimming ASCII spaces, no control
 * characters, valid UTF-8, and at least one letter or digit (so it has a `MatchKey`).
 *
 * `trim($raw, ' ')`, never `trim()`: the default list strips "\0" (`ArticleTitle`'s reason).
 */
final readonly class GearName
{
    /** Also the width of the `name` and `match_key` columns: a key is never longer than its name. */
    public const int MAX_LENGTH = 100;

    private function __construct(
        private string $value,
        private MatchKey $key,
    ) {
    }

    /**
     * @throws InvalidGearName
     */
    public static function fromString(string $raw): self
    {
        $trimmed = trim($raw, ' ');
        $key = MatchKey::of($trimmed);

        if (null === $key || mb_strlen($trimmed) > self::MAX_LENGTH || 0 !== preg_match('/\p{Cc}/u', $trimmed)) {
            throw InvalidGearName::create();
        }

        return new self($trimmed, $key);
    }

    public function key(): MatchKey
    {
        return $this->key;
    }

    public function toString(): string
    {
        return $this->value;
    }
}

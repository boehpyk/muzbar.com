<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidPhoneNumber;

/**
 * **Copied, not shared — ADR-0036 D6.** The twin is `App\Domain\Listing\ValueObject\PhoneNumber`;
 * a fix there is not a fix here, on purpose (two owners, rules that may diverge).
 *
 * A place's phone number, in international form ("+46701234567"). Typed with its country code —
 * `+` or `00` — and digits, spaces or hyphens; stored as `+` and 7–15 digits (E.164's length), the
 * country code never starting with 0. No per-country rules: a well-formed number that no network
 * routes is accepted (plan Q4's ceiling — a library would be the upgrade).
 *
 * A closed ASCII whitelist, deliberately **without `/u`** (seller-contact-handles plan D8): every
 * byte outside it — NUL, control characters, invalid UTF-8, full-width or Arabic-Indic digits — fails the same pattern, so
 * none can reach the column (pdo_pgsql truncates at NUL; invalid UTF-8 is SQLSTATE 22021). `/D`
 * keeps `$` from matching before a trailing "\n". Trim is `trim(' ')`, never `trim()`: the default
 * list strips "\0" and would launder the very byte the whitelist refuses.
 *
 * A blank field is the caller's null (no number), never handed here.
 */
final readonly class PhoneNumber
{
    /** Longest accepted input, in bytes, after trimming ASCII spaces. */
    public const int MAX_INPUT_LENGTH = 32;

    /** Also the width of the `phone` column: `+` and at most 15 digits. */
    public const int MAX_LENGTH = 16;

    private function __construct(
        private string $value,
    ) {
    }

    /**
     * @throws InvalidPhoneNumber
     */
    public static function fromInput(string $raw): self
    {
        $trimmed = trim($raw, ' ');

        if (\strlen($trimmed) > self::MAX_INPUT_LENGTH || 1 !== preg_match('/^(\+|00)[0-9 -]+$/D', $trimmed)) {
            throw InvalidPhoneNumber::create();
        }

        $digits = str_replace([' ', '-'], '', str_starts_with($trimmed, '+') ? substr($trimmed, 1) : substr($trimmed, 2));

        if (1 !== preg_match('/^[1-9][0-9]{6,14}$/D', $digits)) {
            throw InvalidPhoneNumber::create();
        }

        return new self('+'.$digits);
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

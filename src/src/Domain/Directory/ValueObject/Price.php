<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidPrice;

/**
 * A room's hourly rate: a whole number of **minor units** (cents, öre) and a `Currency`.
 *
 * COPIED, NOT SHARED — ADR-0037 D6. The twin is Listing's `Price` (`App\Domain\Listing\ValueObject\
 * Price`); Directory may not import it (`DirectoryIsolationTest`). The parsing, range and output are
 * the same file; the **one deliberate divergence** is {@see InvalidPrice}: Directory's messages are
 * fixed and never echo the input (ADR-0036's rule for every Directory value object). Two owners'
 * rules, free to diverge — do not "deduplicate" them into a shared type.
 *
 * WHY MINOR UNITS AND STRING PARSING. Every arithmetic path here is on integers and strings; no
 * binary fraction is ever involved, because one would round money: through a double, 1.15 × 100
 * truncates to 114 and 0.29 × 100 to 28. The decimal text is split at its separator, the fraction
 * is right-padded to the currency's number of minor units, and the two halves are combined as
 * integers.
 *
 * WHY THE COMMA. Swedish owners type "250,50", so `,` is accepted as the decimal separator alongside
 * `.`. Thousands separators ("1 234,50") are refused: they are locale-dependent and ambiguous.
 *
 * Range: 1 … 999 999 999 minor units (9 999 999.99 at two decimals) — no free, no zero (a free room
 * leaves the rate blank). Only ASCII digits are accepted, at most 7 before the separator.
 *
 * Not an embeddable: it is stored inside the place's `rooms` jsonb (ADR-0037 D3). No ordering, and
 * nothing across currencies.
 */
final readonly class Price
{
    public const int MAX_MINOR_UNITS = 999_999_999;

    /** Digits before the separator: 7 is the most that keeps 2-decimal prices under the maximum. */
    private const int MAX_INTEGER_DIGITS = 7;

    private function __construct(
        private int $amountInMinorUnits,
        private Currency $currency,
    ) {
    }

    /**
     * @throws InvalidPrice
     */
    public static function fromMinorUnits(int $amountInMinorUnits, Currency $currency): self
    {
        if ($amountInMinorUnits < 1 || $amountInMinorUnits > self::MAX_MINOR_UNITS) {
            throw InvalidPrice::outOfRange();
        }

        return new self($amountInMinorUnits, $currency);
    }

    /**
     * Parses what an owner typed: "250.5", "250,50", " 7 ".
     *
     * @throws InvalidPrice
     */
    public static function fromDecimal(string $value, Currency $currency): self
    {
        $trimmed = trim($value);
        $minorUnits = $currency->minorUnits();

        // No `u` modifier: `[0-9]` and `\d` then match ASCII digits only, never "١٢". `D`: a bare
        // `$` would also match before a trailing "\n".
        $pattern = 0 === $minorUnits
            ? \sprintf('/^([0-9]{1,%d})$/D', self::MAX_INTEGER_DIGITS)
            : \sprintf('/^([0-9]{1,%d})(?:[.,]([0-9]{1,%d}))?$/D', self::MAX_INTEGER_DIGITS, $minorUnits);

        if (1 !== preg_match($pattern, $trimmed, $parts)) {
            throw InvalidPrice::malformed();
        }

        $whole = (int) $parts[1];
        $fraction = (int) str_pad($parts[2] ?? '', $minorUnits, '0');

        return self::fromMinorUnits($whole * 10 ** $minorUnits + $fraction, $currency);
    }

    public function amountInMinorUnits(): int
    {
        return $this->amountInMinorUnits;
    }

    public function currency(): Currency
    {
        return $this->currency;
    }

    /** "250.00" for 25000 SEK — always every minor digit, `.` as the separator. */
    public function toDecimalString(): string
    {
        $minorUnits = $this->currency->minorUnits();

        if (0 === $minorUnits) {
            return (string) $this->amountInMinorUnits;
        }

        $scale = 10 ** $minorUnits;

        return \sprintf(
            '%d.%s',
            intdiv($this->amountInMinorUnits, $scale),
            str_pad((string) ($this->amountInMinorUnits % $scale), $minorUnits, '0', \STR_PAD_LEFT),
        );
    }

    public function equals(self $other): bool
    {
        return $this->amountInMinorUnits === $other->amountInMinorUnits
            && $this->currency === $other->currency;
    }
}

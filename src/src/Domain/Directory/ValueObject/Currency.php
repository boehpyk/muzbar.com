<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidPrice;

/**
 * The currencies a room's rate may be in: a closed allow-list of ISO 4217 codes.
 *
 * COPIED, NOT SHARED — ADR-0037 D6. The twin is Listing's `Currency`, which Search mirrors because
 * it reads Listing's `price_currency` column. Nothing reads Directory's rate, so this copy is
 * **deliberately unmirrored** (no `CurrencyMirrorTest`): two owners' allow-lists, free to diverge.
 * Removing a code is a data question first — a stored room naming it no longer hydrates (ADR-0037
 * D11, the `UAH` lesson).
 *
 * The cases are named by their ISO code rather than in TitleCase, on purpose: the code *is* the
 * name everybody uses, and the backing value is what the stored room holds.
 */
enum Currency: string
{
    case USD = 'USD';
    case EUR = 'EUR';
    case SEK = 'SEK';

    /**
     * Strict: exact, upper-case codes only — the value comes from a select the form built from
     * `cases()`, so anything else is a tampered request, not a typo to forgive.
     *
     * @throws InvalidPrice
     */
    public static function fromCode(string $code): self
    {
        return self::tryFrom($code) ?? throw InvalidPrice::unsupportedCurrency();
    }

    /**
     * Digits after the decimal separator. All three allowed currencies have 2, but the number is
     * asked for rather than assumed, so a 0-decimal currency (JPY) is an explicit addition here and
     * not a silent ×100 bug in `Price`.
     */
    public function minorUnits(): int
    {
        return match ($this) {
            self::USD, self::EUR, self::SEK => 2,
        };
    }
}

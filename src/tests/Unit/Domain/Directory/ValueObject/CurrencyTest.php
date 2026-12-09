<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidPrice;
use App\Domain\Directory\ValueObject\Currency;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** directory-rooms-equipment AC-4: Directory's own Currency (no mirror test, plan D6). */
final class CurrencyTest extends TestCase
{
    public function testTheCasesAreExactlyTheAllowedCodes(): void
    {
        self::assertSame(
            ['USD', 'EUR', 'SEK'],
            array_map(static fn (Currency $c): string => $c->name, Currency::cases()),
        );
        foreach (Currency::cases() as $currency) {
            self::assertSame($currency->name, $currency->value);
        }
    }

    public function testEveryCurrencyHasTwoMinorUnits(): void
    {
        foreach (Currency::cases() as $currency) {
            self::assertSame(2, $currency->minorUnits());
        }
    }

    public function testFromCodeResolvesAnExactCode(): void
    {
        self::assertSame(Currency::SEK, Currency::fromCode('SEK'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unsupported(): iterable
    {
        yield 'not on the list' => ['GBP'];
        yield 'lower case' => ['eur'];
        yield 'empty' => [''];
        yield 'UAH' => ['UAH'];
    }

    #[DataProvider('unsupported')]
    public function testFromCodeRejectsAnythingElse(string $code): void
    {
        try {
            Currency::fromCode($code);
            self::fail('Expected InvalidPrice.');
        } catch (InvalidPrice $e) {
            self::assertSame('Choose USD, EUR or SEK.', $e->getMessage());
        }
    }
}

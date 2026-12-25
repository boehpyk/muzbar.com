<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\InvalidGearName;
use App\Domain\Editorial\ValueObject\GearName;
use App\Domain\Editorial\ValueObject\MatchKey;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** gear-reference AC-1 (the key, G-2) and AC-2 (the name, G-1). */
final class MatchKeyTest extends TestCase
{
    #[DataProvider('same')]
    public function testCaseSpacesAndPunctuationDoNotMatter(string $a, string $b): void
    {
        self::assertNotNull(MatchKey::of($a));
        self::assertEquals(MatchKey::of($a), MatchKey::of($b));
    }

    /** @return iterable<array{string, string}> */
    public static function same(): iterable
    {
        yield ['SH-200', 'sh 200'];
        yield ['SH200', ' S.H./200 '];
        yield ['Hughes & Kettner', 'hughes&kettner'];
        yield ['Ямаха', 'ЯМАХА'];
        yield 'composed and decomposed accents' => ['Höfner', "Ho\u{308}fner"];
        yield ['Рифей', "Рифеи\u{306}"];
    }

    #[DataProvider('different')]
    public function testPlusSharpAccentsAndAlphabetsDoMatter(string $a, string $b): void
    {
        self::assertNotNull(MatchKey::of($a));
        self::assertNotEquals(MatchKey::of($a), MatchKey::of($b));
    }

    /** @return iterable<array{string, string}> */
    public static function different(): iterable
    {
        yield ['XL', 'XL+'];
        yield ['B7', 'B7+'];
        yield ['C', 'C#'];
        yield ['Höfner', 'Hofner'];
        yield 'Latin and Cyrillic C' => ['C850', 'С850'];
        yield ['Hughes & Kettner', 'Hughes and Kettner'];
    }

    #[DataProvider('keyless')]
    public function testANameWithoutALetterOrDigitHasNoKeyAndIsNoName(string $name): void
    {
        self::assertNull(MatchKey::of($name));
        $this->expectException(InvalidGearName::class);
        GearName::fromString($name);
    }

    /** @return iterable<array{string}> */
    public static function keyless(): iterable
    {
        yield from [[''], ['  '], ['.'], ['-'], ['+'], ['#'], ["Rol\xC3"]];
    }

    /** The key is persisted: a drift here strands every stored row (see `MatchKey`). */
    public function testTheKeysArePinnedToLiterals(): void
    {
        self::assertSame('microkorgxl+', MatchKey::of('microKORG XL+')?->toString());
        self::assertSame('hugheskettner', MatchKey::of('Hughes & Kettner')?->toString());
        // One letter, one lower case, wherever it stands: `mb_strtolower` would end this in "ς".
        self::assertSame('ηχοσ', MatchKey::of('ΗΧΟΣ')?->toString());
    }

    public function testAKeyIsNeverLongerThanItsName(): void
    {
        $key = GearName::fromString(str_repeat('İ', GearName::MAX_LENGTH))->key()->toString();

        self::assertLessThanOrEqual(GearName::MAX_LENGTH, mb_strlen($key));
    }

    public function testANameIsTrimmedOfSpacesAndHoldsOneToAHundredCharacters(): void
    {
        self::assertSame('Roland', GearName::fromString('  Roland ')->toString());
        self::assertSame('B', GearName::fromString('B')->toString());
        self::assertSame(str_repeat('ж', 100), GearName::fromString(str_repeat('ж', 100))->toString());
    }

    #[DataProvider('badNames')]
    public function testABadNameIsRefusedNotTidied(string $name): void
    {
        $this->expectException(InvalidGearName::class);
        GearName::fromString($name);
    }

    /** @return iterable<array{string}> */
    public static function badNames(): iterable
    {
        yield from [[str_repeat('a', 101)], ["Roland\0"], ["Rol\nand"], ["Roland\n"], ["\tRoland"]];
    }
}

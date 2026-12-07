<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidProviderName;
use App\Domain\Directory\ValueObject\ProviderName;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** directory-provider-profile AC-3 (name) — D-3. */
final class ProviderNameTest extends TestCase
{
    public function testTrimsAsciiSpacesAndKeepsTheRest(): void
    {
        self::assertSame('Sound Garage', ProviderName::fromString('  Sound Garage  ')->toString());
    }

    public function testAcceptsTheTwoAndHundredCharacterBoundaries(): void
    {
        self::assertSame('ab', ProviderName::fromString('ab')->toString());
        $hundred = str_repeat('ж', 100);

        self::assertSame($hundred, ProviderName::fromString($hundred)->toString());
    }

    public function testRefusesOneAndOneHundredAndOneCharacters(): void
    {
        foreach (['a', str_repeat('ж', 101), '', '   '] as $input) {
            try {
                ProviderName::fromString($input);
                self::fail('Expected InvalidProviderName for length '.mb_strlen($input));
            } catch (InvalidProviderName $e) {
                self::assertSame('Enter a name of 2–100 characters.', $e->getMessage());
            }
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'trailing NUL is refused, not trimmed' => ["Sound Garage\0"];
        yield 'leading NUL' => ["\0Sound Garage"];
        yield 'NUL inside' => ["Sound\0Garage"];
        yield 'tab' => ["Sound\tGarage"];
        yield 'newline' => ["Sound\nGarage"];
        yield 'trailing newline' => ["Sound Garage\n"];
        yield 'DEL' => ["Sound\x7FGarage"];
        yield 'invalid UTF-8' => ["Sound Gara\xC3"];
    }

    #[DataProvider('refused')]
    public function testRefusesControlCharactersAndInvalidUtf8(string $input): void
    {
        $this->expectException(InvalidProviderName::class);

        ProviderName::fromString($input);
    }

    public function testTheRefusalMessageEchoesNoInput(): void
    {
        try {
            ProviderName::fromString("MARKER\0");
            self::fail('Expected a refusal.');
        } catch (InvalidProviderName $e) {
            self::assertStringNotContainsString('MARKER', $e->getMessage());
        }
    }

    public function testEquality(): void
    {
        self::assertTrue(ProviderName::fromString(' Ab ')->equals(ProviderName::fromString('Ab')));
        self::assertFalse(ProviderName::fromString('Ab')->equals(ProviderName::fromString('Ac')));
    }
}

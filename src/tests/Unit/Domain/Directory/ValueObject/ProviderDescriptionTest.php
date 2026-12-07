<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidProviderDescription;
use App\Domain\Directory\ValueObject\ProviderDescription;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** directory-provider-profile AC-3 (description) — D-4. */
final class ProviderDescriptionTest extends TestCase
{
    public function testEmptyIsTheEmptyString(): void
    {
        self::assertSame('', ProviderDescription::fromString('')->toString());
        self::assertSame('', ProviderDescription::fromString(" \n\t ")->toString());
    }

    public function testKeepsLineBreaksAndTabsInside(): void
    {
        self::assertSame("Two rooms.\r\n\tBacklined.", ProviderDescription::fromString("Two rooms.\r\n\tBacklined.")->toString());
    }

    public function testAcceptsFiveThousandAndRefusesFiveThousandAndOne(): void
    {
        $max = str_repeat('ж', ProviderDescription::MAX_LENGTH);
        self::assertSame($max, ProviderDescription::fromString($max)->toString());

        try {
            ProviderDescription::fromString($max.'ж');
            self::fail('Expected InvalidProviderDescription.');
        } catch (InvalidProviderDescription $e) {
            self::assertSame('Keep the description under 5,000 characters.', $e->getMessage());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'NUL' => ["Two\0rooms"];
        yield 'trailing NUL is not trimmed' => ["Two rooms\0"];
        yield 'SOH' => ["Two\x01rooms"];
        yield 'DEL' => ["Two\x7Frooms"];
        yield 'vertical tab' => ["Two\x0Brooms"];
        yield 'invalid UTF-8' => ["Two roo\xC3"];
    }

    #[DataProvider('refused')]
    public function testRefusesOtherControlCharactersAndInvalidUtf8(string $input): void
    {
        try {
            ProviderDescription::fromString($input);
            self::fail('Expected InvalidProviderDescription.');
        } catch (InvalidProviderDescription $e) {
            self::assertSame('The description contains characters that aren\'t allowed.', $e->getMessage());
        }
    }
}

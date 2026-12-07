<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidPhoneNumber;
use App\Domain\Directory\ValueObject\PhoneNumber;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * directory-provider-profile AC-4: Directory's copy accepts and refuses exactly what Listing's does
 * (seller-contact-handles AC-1/AC-2, copied as data). Copied, not shared: ADR-0036 D6.
 */
final class PhoneNumberTest extends TestCase
{
    #[TestWith(['+46701234567'])]
    #[TestWith(['+46 70 123 45 67'])]
    #[TestWith(['+46-70-123-45-67'])]
    #[TestWith(['0046 70 123 45 67'])]
    #[TestWith(['  +46 70 123 45 67  '])]
    public function testNormalisesEveryAcceptedSpellingToTheSameE164Form(string $input): void
    {
        self::assertSame('+46701234567', PhoneNumber::fromInput($input)->toString());
    }

    public function testAcceptsANumberWithAnotherCountryCode(): void
    {
        self::assertSame('+12025550123', PhoneNumber::fromInput('+1 2025550123')->toString());
    }

    public function testAcceptsTheSevenAndFifteenDigitBoundaries(): void
    {
        self::assertSame('+2981234', PhoneNumber::fromInput('+2981234')->toString());
        self::assertSame('+123456789012345', PhoneNumber::fromInput('+123456789012345')->toString());
        self::assertSame(PhoneNumber::MAX_LENGTH, \strlen(PhoneNumber::fromInput('+123456789012345')->toString()));
    }

    public function testTwoNumbersTypedDifferentlyAreEqual(): void
    {
        self::assertTrue(PhoneNumber::fromInput('+46 70 123 45 67')->equals(PhoneNumber::fromInput('0046-70-123-45-67')));
        self::assertFalse(PhoneNumber::fromInput('+46701234567')->equals(PhoneNumber::fromInput('+46701234568')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'national, no country code' => ['0701234567'];
        yield 'digits without + or 00' => ['46701234567'];
        yield 'country code starts with 0 after +' => ['+0461234567'];
        yield 'country code starts with 0 after 00' => ['000461234567'];
        yield 'six digits' => ['+123456'];
        yield 'sixteen digits' => ['+1234567890123456'];
        yield 'double plus' => ['++46701234567'];
        yield 'parenthesised trunk zero' => ['+46 (0)70 123'];
        yield 'dots' => ['+46.70.123'];
        yield 'slash' => ['+46/70'];
        yield 'letters' => ['+46 70 abc'];
        yield 'tel: scheme' => ['tel:+46701234567'];
        yield 'over 32 bytes, digits otherwise valid' => ['+12'.str_repeat(' ', 25).'34567'];
        yield 'NUL inside' => ["+4670\0123456"];
        yield 'DEL inside' => ["+4670\x7F123456"];
        yield 'invalid UTF-8' => ["+4670\xC3"];
        yield 'full-width digits and plus' => ['＋４６７０１２３４５６７'];
        yield 'Arabic-Indic digits' => ['+٤٦٧٠١٢٣٤٥٦٧'];
        yield 'ASCII country code then Arabic-Indic digits (a /u + \\d pattern lets these through)' => ['+46٧٠١٢٣٤٥٦٧'];
        yield 'trailing newline (/D)' => ["+46701234567\n"];
        yield 'trailing NUL is not trimmed' => ["+46701234567\0"];
        yield 'tab inside' => ["+46\t701234567"];
        yield 'empty' => [''];
        yield 'plus only' => ['+'];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refused')]
    public function testRefusesEverythingOutsideTheWhitelist(string $input): void
    {
        $this->expectException(InvalidPhoneNumber::class);

        PhoneNumber::fromInput($input);
    }

    public function testTheOverlongFixtureIsRefusedOnLengthAloneAndTheSameNumberWithinTheBoundIsAccepted(): void
    {
        $long = '+12'.str_repeat(' ', 25).'34567';
        $short = '+12'.str_repeat(' ', 24).'34567';

        self::assertSame(PhoneNumber::MAX_INPUT_LENGTH + 1, \strlen($long));
        self::assertSame(PhoneNumber::MAX_INPUT_LENGTH, \strlen($short));
        self::assertSame('+1234567', PhoneNumber::fromInput($short)->toString());
        $this->expectException(InvalidPhoneNumber::class);

        PhoneNumber::fromInput($long);
    }

    public function testTheRefusalMessageIsFixedAndContainsNoPartOfTheInput(): void
    {
        $messages = [];
        foreach (['0701234567-MARKER-8855', '+99 88 77 66 55 4433 2211 0099 88', "+4670\0MARKER"] as $input) {
            try {
                PhoneNumber::fromInput($input);
                self::fail('Expected a refusal for '.$input);
            } catch (InvalidPhoneNumber $e) {
                $messages[] = $e->getMessage();
                self::assertStringNotContainsString('MARKER', $e->getMessage());
                self::assertStringNotContainsString('8855', $e->getMessage());
                self::assertStringNotContainsString('4433', $e->getMessage());
            }
        }

        self::assertCount(1, array_unique($messages), 'The message varies with the input, so it must be echoing some of it.');
    }

    /**
     * A `/u` flag with `\d` would match Unicode digits, and a `/u` pattern would also turn invalid
     * UTF-8 into a `false` instead of a clean mismatch. Strings only, comments excluded.
     */
    public function testNoPatternInTheSourceCarriesTheUnicodeFlagAndEveryOneCarriesD(): void
    {
        $file = \dirname(__DIR__, 5).'/src/Domain/Directory/ValueObject/PhoneNumber.php';
        $patterns = [];
        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            if (\is_array($token) && \T_CONSTANT_ENCAPSED_STRING === $token[0] && str_starts_with($token[1], "'/")) {
                $patterns[] = $token[1];
            }
        }

        self::assertCount(2, $patterns, 'The scan did not find PhoneNumber\'s two patterns, so it proves nothing.');
        foreach ($patterns as $pattern) {
            $flags = substr($pattern, (int) strrpos($pattern, '/') + 1, -1);
            self::assertStringNotContainsString('u', $flags, 'Unicode flag in '.$pattern);
            self::assertStringContainsString('D', $flags, 'Missing /D in '.$pattern);
        }
    }
}

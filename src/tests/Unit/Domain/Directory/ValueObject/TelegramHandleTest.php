<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidTelegramHandle;
use App\Domain\Directory\ValueObject\TelegramHandle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

/**
 * directory-provider-profile AC-4: seller-contact-handles AC-3/AC-4, copied as data (ADR-0036 D6).
 */
final class TelegramHandleTest extends TestCase
{
    #[TestWith(['bassmax', 'bassmax'])]
    #[TestWith(['@bassmax', 'bassmax'])]
    #[TestWith(['BassMax', 'BassMax'])]
    #[TestWith(['bass_max_5', 'bass_max_5'])]
    #[TestWith(['abcde', 'abcde'])]
    #[TestWith(['  @bassmax  ', 'bassmax'])]
    public function testAcceptsAndStoresWithoutTheAtSignKeepingCase(string $input, string $stored): void
    {
        $handle = TelegramHandle::fromInput($input);

        self::assertSame($stored, $handle->toString());
        self::assertStringNotContainsString('@', $handle->toString());
    }

    public function testAcceptsA32CharacterName(): void
    {
        $name = 'a'.str_repeat('b', 30).'c';

        self::assertSame(TelegramHandle::MAX_LENGTH, \strlen($name));
        self::assertSame($name, TelegramHandle::fromInput($name)->toString());
    }

    public function testEqualityIsOnTheStoredValueAndCaseSensitive(): void
    {
        self::assertTrue(TelegramHandle::fromInput('@bassmax')->equals(TelegramHandle::fromInput('bassmax')));
        self::assertFalse(TelegramHandle::fromInput('bassmax')->equals(TelegramHandle::fromInput('BassMax')));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'four characters' => ['abcd'];
        yield 'thirty-three characters' => [str_repeat('a', 33)];
        yield 'leading digit' => ['5bassmax'];
        yield 'leading underscore' => ['_bassmax'];
        yield 'trailing underscore' => ['bassmax_'];
        yield 'double underscore' => ['bass__max'];
        yield 'two at signs' => ['@@bassmax'];
        yield 'space inside' => ['bass max'];
        yield 'hyphen' => ['bass-max'];
        yield 'dot' => ['bass.max'];
        yield 't.me path' => ['t.me/bassmax'];
        yield 't.me URL' => ['https://t.me/bassmax'];
        yield 'non-ASCII letter' => ['bassmäx'];
        yield 'trailing NUL' => ["bassmax\0"];
        yield 'control character' => ["bass\x01max"];
        yield 'invalid UTF-8' => ["bassma\xC3"];
        yield 'a phone number' => ['+46701234567'];
        yield 'trailing newline (/D)' => ["bassmax\n"];
        yield 'at sign then space' => ['@ bassmax'];
        yield 'at sign only' => ['@'];
        yield 'empty' => [''];
    }

    #[DataProvider('refused')]
    public function testRefusesEverythingOutsideTheWhitelist(string $input): void
    {
        $this->expectException(InvalidTelegramHandle::class);

        TelegramHandle::fromInput($input);
    }

    public function testTheRefusalMessageIsFixedAndContainsNoPartOfTheInput(): void
    {
        $messages = [];
        foreach (['MARKERx-8855', "zz__MARKER\0", 'https://t.me/MARKERhandle'] as $input) {
            try {
                TelegramHandle::fromInput($input);
                self::fail('Expected a refusal for '.$input);
            } catch (InvalidTelegramHandle $e) {
                $messages[] = $e->getMessage();
                self::assertStringNotContainsString('MARKER', $e->getMessage());
                self::assertStringNotContainsString('8855', $e->getMessage());
            }
        }

        self::assertCount(1, array_unique($messages), 'The message varies with the input, so it must be echoing some of it.');
    }

    public function testNoPatternInTheSourceCarriesTheUnicodeFlagAndEveryOneCarriesD(): void
    {
        $file = \dirname(__DIR__, 5).'/src/Domain/Directory/ValueObject/TelegramHandle.php';
        $patterns = [];
        foreach (token_get_all((string) file_get_contents($file)) as $token) {
            if (\is_array($token) && \T_CONSTANT_ENCAPSED_STRING === $token[0] && str_starts_with($token[1], "'/")) {
                $patterns[] = $token[1];
            }
        }

        self::assertCount(1, $patterns, 'The scan did not find TelegramHandle\'s pattern, so it proves nothing.');
        $flags = substr($patterns[0], (int) strrpos($patterns[0], '/') + 1, -1);
        self::assertStringNotContainsString('u', $flags);
        self::assertStringContainsString('D', $flags);
    }
}

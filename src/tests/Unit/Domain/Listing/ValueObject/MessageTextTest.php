<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Listing\ValueObject;

use App\Domain\Listing\Exception\InvalidMessageText;
use App\Domain\Listing\ValueObject\MessageText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * seller-contact-relay AC-1, AC-2 and AC-23 — `MessageText`, pure (no kernel).
 */
final class MessageTextTest extends TestCase
{
    // ---------------------------------------------------------------- AC-1

    public function testAPlainQuestionIsKept(): void
    {
        self::assertSame('Is it still available?', MessageText::fromString('Is it still available?')->toString());
    }

    public function testInnerLineBreaksAndTabsAreKeptByteForByte(): void
    {
        $raw = "Hello\nsecond\r\nthird\tfourth";

        self::assertSame($raw, MessageText::fromString($raw)->toString());
    }

    public function testExactlyTwoThousandCharactersAreAccepted(): void
    {
        self::assertSame(2000, mb_strlen(MessageText::fromString(str_repeat('a', 2000))->toString()));
    }

    public function testTwoThousandMultiByteCharactersAreAcceptedThoughTheyAreFourThousandBytes(): void
    {
        $raw = str_repeat('é', 2000);
        self::assertSame(4000, \strlen($raw));

        self::assertSame($raw, MessageText::fromString($raw)->toString());
    }

    public function testSurroundingSpaceTabsAndLineBreaksAreTrimmedAndInnerWhitespaceIsKept(): void
    {
        self::assertSame("a \t b\n\nc", MessageText::fromString(" \t\n\ra \t b\n\nc \r\n\t ")->toString());
    }

    public function testTheLengthIsCountedInCharactersAfterTrimming(): void
    {
        self::assertSame(2000, mb_strlen(MessageText::fromString('  '.str_repeat('é', 2000)."\n")->toString()));
    }

    // ---------------------------------------------------------------- AC-2

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedByBothDoors(): iterable
    {
        yield 'empty' => [''];
        yield 'blank after trim' => [" \n\t\r "];
        yield '2001 characters' => [str_repeat('a', 2001)];
        yield '2001 multi-byte characters' => [str_repeat('é', 2001)];
        yield 'inner NUL' => ["Hi\0there"];
        yield 'trailing NUL (a default trim() would launder it)' => ["Hi\0"];
        yield 'leading NUL' => ["\0Hi"];
        yield 'vertical tab' => ["Hi\x0B"];
        yield 'DEL' => ["Hi\x7F"];
        yield 'ESC sequence' => ["\x1B[31mred"];
        yield 'NEL, a C1 control' => ["Hi\u{0085}"];
        yield 'invalid UTF-8' => ["ab\xC3"];
        yield 'invalid UTF-8 inside otherwise blank text' => ["  \xC3  "];
    }

    #[DataProvider('refusedByBothDoors')]
    public function testFromStringRefusesIt(string $raw): void
    {
        $this->expectException(InvalidMessageText::class);

        MessageText::fromString($raw);
    }

    #[DataProvider('refusedByBothDoors')]
    public function testFirstMessageRefusesIt(string $raw): void
    {
        $this->expectException(InvalidMessageText::class);

        MessageText::firstMessage($raw);
    }

    public function testEachRefusalSaysItsFixedSentence(): void
    {
        self::assertSame('Write a message.', $this->refusal(' '));
        self::assertSame('Keep your message under 2000 characters.', $this->refusal(str_repeat('a', 2001)));
        self::assertSame("Your message contains characters we can't send. Remove them and try again.", $this->refusal("Hi\0"));
        self::assertSame("Your message contains characters we can't send. Remove them and try again.", $this->refusal("ab\xC3"));
    }

    public function testNoRefusalEchoesAnyPartOfTheInput(): void
    {
        $canary = 'CANARY-7731';

        foreach ([$canary."\0", "\x1B".$canary, $canary."\xC3", str_repeat($canary, 200)] as $raw) {
            self::assertStringNotContainsString($canary, $this->refusal($raw));
            self::assertStringNotContainsString((string) \strlen($raw), $this->refusal($raw), 'The input length must not be echoed either.');
        }
    }

    public function testALinkRefusalEchoesNothingOfTheInputEither(): void
    {
        try {
            MessageText::firstMessage('see CANARY-7731.example.com now');
            self::fail('Expected a refusal.');
        } catch (InvalidMessageText $e) {
            self::assertStringNotContainsString('CANARY', $e->getMessage());
            self::assertSame("Links aren't allowed in a first message.", $e->getMessage());
        }
    }

    /** Mutation (i): PHP's default `trim()` list would strip `\0` and `\x0B` and launder them. */
    public function testEveryTrimCallInTheSourceNamesItsCharacterList(): void
    {
        $code = '';
        foreach (token_get_all((string) file_get_contents(\dirname(__DIR__, 5).'/src/Domain/Listing/ValueObject/MessageText.php')) as $token) {
            if (\is_array($token)) {
                $code .= \in_array($token[0], [\T_COMMENT, \T_DOC_COMMENT], true) ? '' : $token[1];
            } else {
                $code .= $token;
            }
        }

        $found = preg_match_all('/(?<![\w>:$])(?:l|r)?trim\s*\(([^()]*)\)/', $code, $calls);
        self::assertGreaterThan(0, $found, 'The scan found no trim() call, so it would pass vacuously.');
        foreach ($calls[1] as $arguments) {
            self::assertMatchesRegularExpression('/,\s*(["\']).*\1\s*$/s', $arguments, 'trim() without an explicit character list: "'.$arguments.'"');
        }
    }

    // ---------------------------------------------------------------- AC-23

    /**
     * @return iterable<string, array{string}>
     */
    public static function links(): iterable
    {
        foreach ([
            'http scheme' => 'http://x.y',
            'upper-case https scheme' => 'HTTPS://example.org/a',
            'ftp scheme' => 'ftp://h',
            'www' => 'www.example',
            'upper-case WWW' => 'WWW.Example',
            'bare domain' => 'example.com',
            'upper-case domain with a path' => 'Example.COM/path',
            'domain before a full stop' => 'see example.com.',
            'three labels' => 'shop.example.co.uk',
            'short link' => 't.me/bassmax',
            'email address' => 'bob@gmail.com',
            'full-width dot U+FF0E' => "example\u{FF0E}com",
            'ideographic full stop U+3002' => "example\u{3002}com",
            'zero-width space inside the name' => "exam\u{200B}ple.com",
            'zero-width space before the dot' => "example\u{200B}.com",
            'word joiner after the dot' => "example.\u{2060}com",
        ] as $name => $raw) {
            yield $name => [$raw];
        }
    }

    #[DataProvider('links')]
    public function testFirstMessageRefusesALink(string $raw): void
    {
        try {
            MessageText::firstMessage($raw);
            self::fail('Expected InvalidMessageText::containsLink() for '.json_encode($raw));
        } catch (InvalidMessageText $e) {
            self::assertSame("Links aren't allowed in a first message.", $e->getMessage());
        }
    }

    #[DataProvider('links')]
    public function testFromStringAcceptsEveryLinkBecauseAnAnswerIsExempt(string $raw): void
    {
        self::assertSame($raw, MessageText::fromString($raw)->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function notLinks(): iterable
    {
        foreach ([
            'e.g.' => 'e.g. the neck',
            'i.e.' => 'i.e. yes',
            'a measurement' => '3.5mm jack',
            'a weight' => '1.5 kg',
            'a version' => 'v2.0',
            'a number sign' => 'No.1',
            'a missing space after a full stop' => 'Sounds great.Thanks!',
            'a question' => 'Is it still available?',
            'a phone number' => '+46 70 123 45 67',
            'a Telegram handle' => '@bassmax',
            'a family emoji with ZWJs' => "\u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}",
            'a word containing a TLD' => 'community',
            'the recorded ceiling: an unlisted TLD' => 'пример.рф',
            'the recorded ceiling: spelled out' => 'example dot com',
        ] as $name => $raw) {
            yield $name => [$raw];
        }
    }

    #[DataProvider('notLinks')]
    public function testFirstMessageAcceptsItAndReturnsItByteForByte(string $raw): void
    {
        self::assertSame($raw, MessageText::firstMessage($raw)->toString());
    }

    public function testTheProbeNeverAltersWhatIsReturnedEvenWhenItFoldsAndStripsToCheck(): void
    {
        // Contains a ZWJ, a soft hyphen (both \p{Cf}) and upper case: the probe strips and lower-cases
        // them to look, but the text that is relayed is the input.
        $raw = "Gr\u{00AD}EAT bass \u{1F468}\u{200D}\u{1F469}\u{200D}\u{1F467}";

        self::assertSame($raw, MessageText::firstMessage($raw)->toString());
    }

    public function testFirstMessageTrimsLikeFromString(): void
    {
        self::assertSame('Is it still available?', MessageText::firstMessage("  Is it still available?\n")->toString());
    }

    private function refusal(string $raw): string
    {
        try {
            MessageText::fromString($raw);
        } catch (InvalidMessageText $e) {
            return $e->getMessage();
        }

        self::fail('Expected a refusal.');
    }
}

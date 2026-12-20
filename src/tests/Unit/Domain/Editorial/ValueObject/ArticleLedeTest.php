<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\InvalidArticleLede;
use App\Domain\Editorial\ValueObject\ArticleLede;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** editorial-articles AC-2 (lede) — E-3. */
final class ArticleLedeTest extends TestCase
{
    public function testAcceptsOneAndThreeHundredCharacters(): void
    {
        self::assertSame('A', ArticleLede::fromString('A')->toString());
        $max = str_repeat('ж', 300);

        self::assertSame($max, ArticleLede::fromString($max)->toString());
    }

    public function testRefusesThreeHundredAndOneCharacters(): void
    {
        $this->expectException(InvalidArticleLede::class);

        ArticleLede::fromString(str_repeat('ж', 301));
    }

    public function testTrimsAsciiSpaces(): void
    {
        self::assertSame('Lede.', ArticleLede::fromString('  Lede. ')->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces only' => ['   '];
        yield 'line feed inside' => ["One\nTwo"];
        yield 'carriage return inside' => ["One\rTwo"];
        yield 'trailing newline' => ["One\n"];
        yield 'trailing NUL is refused, not trimmed' => ["One\0"];
        yield 'tab' => ["One\tTwo"];
        yield 'invalid UTF-8' => ["One\xC3"];
    }

    #[DataProvider('refused')]
    public function testRefusesBlankLineBreaksControlCharactersAndInvalidUtf8(string $input): void
    {
        $this->expectException(InvalidArticleLede::class);

        ArticleLede::fromString($input);
    }

    public function testTheRefusalMessageIsFixedAndEchoesNoInput(): void
    {
        try {
            ArticleLede::fromString("MARKER\n");
            self::fail('Expected a refusal.');
        } catch (InvalidArticleLede $e) {
            self::assertSame('Enter a lede of 1–300 characters, as one paragraph without line breaks.', $e->getMessage());
        }
    }

    public function testEquality(): void
    {
        self::assertTrue(ArticleLede::fromString(' Ab ')->equals(ArticleLede::fromString('Ab')));
        self::assertFalse(ArticleLede::fromString('Ab')->equals(ArticleLede::fromString('Ac')));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\InvalidArticleTitle;
use App\Domain\Editorial\ValueObject\ArticleTitle;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** editorial-articles AC-1 (title) — E-2. */
final class ArticleTitleTest extends TestCase
{
    public function testAcceptsOneAndOneHundredFiftyCharacters(): void
    {
        self::assertSame('A', ArticleTitle::fromString('A')->toString());
        $max = str_repeat('ж', 150);

        self::assertSame($max, ArticleTitle::fromString($max)->toString());
    }

    public function testRefusesOneHundredFiftyOneCharacters(): void
    {
        $this->expectException(InvalidArticleTitle::class);

        ArticleTitle::fromString(str_repeat('ж', 151));
    }

    public function testTrimsAsciiSpaces(): void
    {
        self::assertSame('Title', ArticleTitle::fromString('  Title ')->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'empty' => [''];
        yield 'spaces only' => ['   '];
        yield 'trailing NUL is refused, not trimmed' => ["Title\0"];
        yield 'NUL inside' => ["Ti\0tle"];
        yield 'tab' => ["Ti\ttle"];
        yield 'newline' => ["Ti\ntle"];
        yield 'trailing newline' => ["Title\n"];
        yield 'DEL' => ["Ti\x7Ftle"];
        yield 'invalid UTF-8' => ["T\xC3"];
    }

    #[DataProvider('refused')]
    public function testRefusesBlankControlCharactersAndInvalidUtf8(string $input): void
    {
        $this->expectException(InvalidArticleTitle::class);

        ArticleTitle::fromString($input);
    }

    public function testTheRefusalMessageIsFixedAndEchoesNoInput(): void
    {
        try {
            ArticleTitle::fromString("MARKER\0");
            self::fail('Expected a refusal.');
        } catch (InvalidArticleTitle $e) {
            self::assertSame('Enter a title of 1–150 characters, on one line.', $e->getMessage());
        }
    }

    public function testEquality(): void
    {
        self::assertTrue(ArticleTitle::fromString(' Ab ')->equals(ArticleTitle::fromString('Ab')));
        self::assertFalse(ArticleTitle::fromString('Ab')->equals(ArticleTitle::fromString('Ac')));
    }
}

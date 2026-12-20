<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\InvalidArticleText;
use App\Domain\Editorial\ValueObject\ArticleText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** editorial-articles AC-3 (text) — E-4. */
final class ArticleTextTest extends TestCase
{
    public function testAcceptsOneCharacterAndTwoHundredThousandCharacters(): void
    {
        self::assertSame('a', ArticleText::fromString('a')->toString());
        $long = str_repeat('x', 200_000);

        self::assertSame($long, ArticleText::fromString($long)->toString());
    }

    public function testKeepsTabsNewlinesAndCarriageReturnsInside(): void
    {
        $source = "# Hi\r\n\r\n\tcode\n\nend";

        self::assertSame($source, ArticleText::fromString($source)->toString());
    }

    public function testTrimsLeadingAndTrailingWhitespaceOnly(): void
    {
        self::assertSame("# Hi\n\nBody", ArticleText::fromString(" \t\n# Hi\n\nBody\r\n ")->toString());
    }

    public function testKeepsMarkupAsWrittenBecauseRenderingIsAnotherLayersJob(): void
    {
        $source = '<script>alert(1)</script>';

        self::assertSame($source, ArticleText::fromString($source."\n")->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace only is blank after trimming' => [" \n\t "];
        yield 'NUL' => ["# Hi\0"];
        yield 'NUL inside' => ["# H\0i"];
        yield 'BEL' => ["\x07"];
        yield 'vertical tab' => ["a\x0Bb"];
        yield 'DEL' => ["a\x7Fb"];
        yield 'invalid UTF-8' => ["abc\xC3"];
    }

    #[DataProvider('refused')]
    public function testRefusesBlankControlCharactersAndInvalidUtf8(string $input): void
    {
        $this->expectException(InvalidArticleText::class);

        ArticleText::fromString($input);
    }

    public function testTheTwoRefusalsHaveTheirOwnMessages(): void
    {
        try {
            ArticleText::fromString(' ');
            self::fail('Expected a refusal.');
        } catch (InvalidArticleText $e) {
            self::assertSame('Write the article text.', $e->getMessage());
        }

        try {
            ArticleText::fromString("a\0b");
            self::fail('Expected a refusal.');
        } catch (InvalidArticleText $e) {
            self::assertSame("The text contains characters that aren't allowed.", $e->getMessage());
        }
    }

    public function testEquality(): void
    {
        self::assertTrue(ArticleText::fromString(" Ab\n")->equals(ArticleText::fromString('Ab')));
        self::assertFalse(ArticleText::fromString('Ab')->equals(ArticleText::fromString('Ac')));
    }
}

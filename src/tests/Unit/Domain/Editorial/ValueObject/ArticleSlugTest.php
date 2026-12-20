<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\InvalidArticleSlug;
use App\Domain\Editorial\ValueObject\ArticleSlug;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** editorial-articles AC-4 (slug) — E-5. */
final class ArticleSlugTest extends TestCase
{
    /**
     * @return iterable<string, array{string, string}>
     */
    public static function accepted(): iterable
    {
        yield 'one letter' => ['a', 'a'];
        yield 'hyphenated' => ['fender-stratocaster', 'fender-stratocaster'];
        yield 'leading digits' => ['2026-winter-namm', '2026-winter-namm'];
        yield 'one hundred characters' => [str_repeat('a', 100), str_repeat('a', 100)];
        yield 'trimmed and lower-cased' => [' Fender-Strat ', 'fender-strat'];
    }

    #[DataProvider('accepted')]
    public function testAccepts(string $input, string $stored): void
    {
        self::assertSame($stored, ArticleSlug::fromString($input)->toString());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refused(): iterable
    {
        yield 'empty' => [''];
        yield 'leading hyphen' => ['-a'];
        yield 'trailing hyphen' => ['a-'];
        yield 'double hyphen' => ['a--b'];
        yield 'underscore' => ['a_b'];
        yield 'non-ASCII letter' => ['å'];
        yield 'space inside' => ['a b'];
        yield 'slash' => ['a/b'];
        yield 'one hundred and one characters' => [str_repeat('a', 101)];
        yield 'trailing NUL is refused, not trimmed' => ["abc\0"];
        yield 'trailing newline' => ["abc\n"];
    }

    #[DataProvider('refused')]
    public function testRefuses(string $input): void
    {
        try {
            ArticleSlug::fromString($input);
            self::fail('Expected InvalidArticleSlug.');
        } catch (InvalidArticleSlug $e) {
            self::assertSame('Use lower-case letters, digits and single hyphens (max 100).', $e->getMessage());
        }
    }

    public function testMaxLengthIsTheColumnWidth(): void
    {
        self::assertSame(100, ArticleSlug::MAX_LENGTH);
    }

    public function testEqualityIgnoresCaseAndSurroundingSpaces(): void
    {
        self::assertTrue(ArticleSlug::fromString(' AB ')->equals(ArticleSlug::fromString('ab')));
        self::assertFalse(ArticleSlug::fromString('ab')->equals(ArticleSlug::fromString('ac')));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\InvalidAltText;
use App\Domain\Editorial\ValueObject\AltText;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** article-header-image AC-1 (E-16). */
final class AltTextTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function accepted(): iterable
    {
        yield 'one character' => ['a', 'a'];
        yield '200 characters' => [str_repeat('a', 200), str_repeat('a', 200)];
        yield '200 Cyrillic characters (400 bytes)' => [str_repeat('ж', 200), str_repeat('ж', 200)];
        yield 'trimmed' => ['  A red guitar ', 'A red guitar'];
    }

    #[DataProvider('accepted')]
    public function testAccepts(string $raw, string $stored): void
    {
        self::assertSame($stored, AltText::fromString($raw)->toString());
    }

    /** @return iterable<string, array{string}> */
    public static function refused(): iterable
    {
        yield '201 characters' => [str_repeat('a', 201)];
        yield '201 Cyrillic characters' => [str_repeat('ж', 201)];
        yield 'empty' => [''];
        yield 'spaces only' => ['   '];
        yield 'a line break' => ["One\nTwo"];
        yield 'a trailing line break' => ["x\n"];
        yield 'a tab' => ["x\t"];
        yield 'a NUL, refused and not trimmed' => ["x\0"];
        yield 'invalid UTF-8' => ["x\xC3\x28"];
    }

    #[DataProvider('refused')]
    public function testRefuses(string $raw): void
    {
        $this->expectException(InvalidAltText::class);

        AltText::fromString($raw);
    }
}

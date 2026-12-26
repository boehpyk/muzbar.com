<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Editorial\ValueObject;

use App\Domain\Editorial\Exception\InvalidHeaderImage;
use App\Domain\Editorial\ValueObject\AltText;
use App\Domain\Editorial\ValueObject\HeaderImage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** article-header-image AC-2 (E-14). */
final class HeaderImageTest extends TestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    public function testHoldsKeySizeAndAltText(): void
    {
        $image = HeaderImage::of(self::KEY, 1, 1, AltText::fromString('A red guitar'));

        self::assertSame([self::KEY, 1, 1, 'A red guitar'], [$image->key(), $image->width(), $image->height(), $image->alt()->toString()]);
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function malformed(): iterable
    {
        yield '31 characters' => [substr(self::KEY, 1), 10, 10];
        yield '33 characters' => [self::KEY.'a', 10, 10];
        yield 'upper case' => [strtoupper(self::KEY), 10, 10];
        yield 'a path' => ['../x', 10, 10];
        yield 'a trailing newline' => [self::KEY."\n", 10, 10];
        yield 'width 0' => [self::KEY, 0, 10];
        yield 'height 0' => [self::KEY, 10, 0];
    }

    #[DataProvider('malformed')]
    public function testRefuses(string $key, int $width, int $height): void
    {
        $this->expectException(InvalidHeaderImage::class);

        HeaderImage::of($key, $width, $height, AltText::fromString('x'));
    }

    public function testDescribedAsChangesOnlyTheAltText(): void
    {
        $before = HeaderImage::of(self::KEY, 300, 200, AltText::fromString('Old'));

        $after = $before->describedAs(AltText::fromString('New'));

        self::assertSame([self::KEY, 300, 200, 'New'], [$after->key(), $after->width(), $after->height(), $after->alt()->toString()]);
        self::assertSame('Old', $before->alt()->toString());
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidPhoto;
use App\Domain\Directory\Exception\PhotoNotFound;
use App\Domain\Directory\Exception\TooManyPhotos;
use App\Domain\Directory\ValueObject\Photo;
use App\Domain\Directory\ValueObject\Photos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** place-photos AC-1 (`Photo`) and AC-2 (`Photos`, D-26). */
final class PhotosTest extends TestCase
{
    private const string KEY = '0123456789abcdef0123456789abcdef';

    public function testAPhotoKeepsItsKeyAndSize(): void
    {
        $photo = Photo::of(self::KEY, 1, 1);

        self::assertSame([self::KEY, 1, 1], [$photo->key(), $photo->width(), $photo->height()]);
    }

    /** @return iterable<string, array{string, int, int}> */
    public static function badPhotos(): iterable
    {
        yield '31 characters' => [substr(self::KEY, 1), 10, 10];
        yield '33 characters' => [self::KEY.'0', 10, 10];
        yield 'upper case' => [strtoupper(self::KEY), 10, 10];
        yield 'not hex' => [str_repeat('g', 32), 10, 10];
        yield 'a path' => ['../x', 10, 10];
        yield 'a trailing newline' => [self::KEY."\n", 10, 10];
        yield 'width 0' => [self::KEY, 0, 10];
        yield 'height 0' => [self::KEY, 10, 0];
    }

    #[DataProvider('badPhotos')]
    public function testABadPhotoIsRefused(string $key, int $width, int $height): void
    {
        $this->expectException(InvalidPhoto::class);

        Photo::of($key, $width, $height);
    }

    /** The texts the owner reads (spec AC-5, AC-6). */
    public function testTheRefusalsCarryTheSpecifiedTexts(): void
    {
        self::assertSame('Use a JPEG, PNG or WebP photo. Animated pictures are not supported.', InvalidPhoto::unusable()->getMessage());
        self::assertStringContainsString('too large', InvalidPhoto::tooLarge()->getMessage());
        self::assertSame('The photo has too many pixels. Use one of at most 25 megapixels.', InvalidPhoto::tooManyPixels()->getMessage());
        self::assertSame('A place can have at most 10 photos. Remove one first.', TooManyPhotos::create()->getMessage());
        self::assertSame('That photo is no longer there.', PhotoNotFound::create()->getMessage());
    }

    private static function photo(int $n): Photo
    {
        return Photo::of(\sprintf('%032x', $n), 100 + $n, 200 + $n);
    }

    private static function photos(int ...$numbers): Photos
    {
        return Photos::of(...array_map(self::photo(...), $numbers));
    }

    /** @return list<int> the photos' numbers, in order */
    private static function order(Photos $photos): array
    {
        return array_map(static fn (Photo $photo): int => (int) hexdec($photo->key()), $photos->toList());
    }

    public function testAddingAppendsAndTheFirstIsTheCover(): void
    {
        $none = Photos::none();
        self::assertNull($none->cover());
        self::assertSame([], $none->toList());

        $photos = $none->with(self::photo(1))->with(self::photo(2));

        self::assertSame([1, 2], self::order($photos));
        self::assertSame(self::photo(1)->key(), $photos->cover()?->key());
        self::assertSame([], $none->toList(), 'Immutable.');
    }

    public function testTenFitAndTheEleventhIsRefusedWithTheListUnchanged(): void
    {
        $nine = self::photos(...range(1, 9));
        self::assertFalse($nine->isFull());
        $ten = $nine->with(self::photo(10));
        self::assertTrue($ten->isFull());
        self::assertSame(10, Photos::MAX);

        try {
            $ten->with(self::photo(11));
            self::fail('An eleventh photo was accepted.');
        } catch (TooManyPhotos) {
        }

        self::assertSame(range(1, 10), self::order($ten));
    }

    public function testARepeatedKeyIsRefusedAndNotAsADomainException(): void
    {
        // A `\DomainException` would propagate and fail: a refused add discards its files (D-29).
        $this->expectException(\InvalidArgumentException::class);

        self::photos(1)->with(self::photo(1));
    }

    public function testRemovingTheFirstMakesTheSecondTheCover(): void
    {
        $photos = self::photos(1, 2, 3)->without(self::photo(1)->key());

        self::assertSame([2, 3], self::order($photos));
        self::assertSame(self::photo(2)->key(), $photos->cover()?->key());
    }

    public function testRemovingAnUnknownKeyChangesNothing(): void
    {
        self::assertSame([1, 2], self::order(self::photos(1, 2)->without(self::photo(9)->key())));
    }

    public function testMakingTheFourthOfFiveTheCoverKeepsTheOthersInOrder(): void
    {
        self::assertSame([4, 1, 2, 3, 5], self::order(self::photos(1, 2, 3, 4, 5)->withCover(self::photo(4)->key())));
    }

    public function testMakingTheCoverTheCoverReturnsTheSameObject(): void
    {
        $photos = self::photos(1, 2, 3);

        self::assertSame($photos, $photos->withCover(self::photo(1)->key()));
    }

    public function testMakingAnUnknownKeyTheCoverIsRefused(): void
    {
        $this->expectException(PhotoNotFound::class);

        self::photos(1, 2)->withCover(self::photo(9)->key());
    }
}

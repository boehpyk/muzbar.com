<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Listing\ValueObject;

use App\Domain\Listing\Exception\InvalidPhoto;
use App\Domain\Listing\Exception\PhotoNotFound;
use App\Domain\Listing\Exception\TooManyPhotos;
use App\Domain\Listing\ValueObject\Photo;
use App\Domain\Listing\ValueObject\Photos;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** listing-photos AC-1 (`Photo`) and AC-2 (`Photos`, L-39). */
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
        yield 'negative width' => [self::KEY, -1, 10];
    }

    #[DataProvider('badPhotos')]
    public function testABadPhotoIsRefused(string $key, int $width, int $height): void
    {
        $this->expectException(InvalidPhoto::class);

        Photo::of($key, $width, $height);
    }

    private static function photo(int $n): Photo
    {
        return Photo::of(str_repeat((string) $n, 32), 100 + $n, 200 + $n);
    }

    private static function photos(int ...$numbers): Photos
    {
        return Photos::of(...array_map(self::photo(...), $numbers));
    }

    /** @return list<int> the first digit of every key, in order */
    private static function order(Photos $photos): array
    {
        return array_map(static fn (Photo $photo): int => (int) $photo->key()[0], $photos->toList());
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

    public function testFiveFitAndTheSixthIsRefusedWithTheListUnchanged(): void
    {
        self::assertFalse(self::photos(1, 2, 3, 4)->isFull());
        $five = self::photos(1, 2, 3, 4)->with(self::photo(5));
        self::assertTrue($five->isFull());

        try {
            $five->with(self::photo(6));
            self::fail('A sixth photo was accepted.');
        } catch (TooManyPhotos) {
        }

        self::assertSame([1, 2, 3, 4, 5], self::order($five));
    }

    public function testARepeatedKeyIsRefused(): void
    {
        $one = self::photos(1);

        try {
            $one->with(self::photo(1));
            self::fail('A repeated key was accepted.');
        } catch (\InvalidArgumentException|\DomainException) {
        }

        self::assertSame([1], self::order($one));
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

    public function testMakingTheCoverTheCoverChangesNothing(): void
    {
        self::assertSame([1, 2, 3], self::order(self::photos(1, 2, 3)->withCover(self::photo(1)->key())));
    }

    public function testMakingAnUnknownKeyTheCoverIsRefused(): void
    {
        $this->expectException(PhotoNotFound::class);

        self::photos(1, 2)->withCover(self::photo(9)->key());
    }
}

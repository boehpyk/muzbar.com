<?php

declare(strict_types=1);

namespace App\Tests\Integration\Media;

use App\Domain\Editorial\Exception\InvalidHeaderImage;
use App\Domain\Editorial\ValueObject\AltText;
use App\Infrastructure\Editorial\Media\ArticleImages;
use App\Infrastructure\Media\MediaStore;
use App\Infrastructure\Media\StoredImage;
use App\Tests\Fixture\FullDisk;
use App\Tests\Fixture\RecordingLogger;
use App\Tests\Support\BuildsImages;
use App\Tests\Support\ClearsMediaDir;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * article-header-image AC-4 … AC-7 against real GD. The committed fixtures under
 * `tests/Fixture/images/` were written by `BuildsImages`: `oriented-6.jpg` = orientedJpeg(6),
 * `oriented-6.webp` = orientedWebp(6, true), `oriented-6-bare-exif.webp` = orientedWebp(6, false),
 * `gps.jpg` = gpsJpeg('MUZBAR-SOURCE-MARKER'), `animated.webp` = animatedWebp().
 */
final class MediaStoreTest extends TestCase
{
    use BuildsImages;
    use ClearsMediaDir;

    private const string FIXTURES = __DIR__.'/../../Fixture/images/';
    private const string UNUSABLE = 'Use a JPEG, PNG or WebP picture. Animated pictures are not supported.';

    private MediaStore $store;

    protected function setUp(): void
    {
        $this->clearMediaDir();
        $this->store = new MediaStore(self::mediaDir(), new RecordingLogger());
    }

    protected function tearDown(): void
    {
        $this->clearMediaDir();
    }

    private function keep(string $bytes): StoredImage
    {
        return $this->store->keep('articles', self::sourceFile($bytes));
    }

    private function stored(StoredImage $image, string $size): string
    {
        return (string) file_get_contents(self::mediaDir().'/articles/'.$image->key.'-'.$size.'.webp');
    }

    private function picture(string $webp): \GdImage
    {
        $image = imagecreatefromstring($webp);
        self::assertNotFalse($image);

        return $image;
    }

    /** @return array{int, int, string} */
    private function shape(string $webp): array
    {
        $info = getimagesizefromstring($webp);
        self::assertNotFalse($info);

        return [$info[0], $info[1], $info['mime']];
    }

    // ---------------------------------------------------------------- AC-4

    /** @return iterable<string, array{int, int, array{int, int}, array{int, int}}> */
    public static function sizes(): iterable
    {
        yield 'landscape' => [3000, 2000, [1600, 1067], [400, 267]];
        yield 'portrait' => [2000, 3000, [1067, 1600], [267, 400]];
        yield 'small, never enlarged' => [300, 200, [300, 200], [300, 200]];
        yield 'a strip' => [5000, 1, [1600, 1], [400, 1]];
    }

    /**
     * @param array{int, int} $large
     * @param array{int, int} $thumb
     */
    #[DataProvider('sizes')]
    public function testStoresALargeAndAThumbnailWebp(int $width, int $height, array $large, array $thumb): void
    {
        $image = $this->keep(self::plain($width, $height));

        self::assertSame([...$large, 'image/webp'], $this->shape($this->stored($image, 'large')));
        self::assertSame([...$thumb, 'image/webp'], $this->shape($this->stored($image, 'thumb')));
        self::assertSame($large, [$image->width, $image->height], 'The stored size is the large file\'s.');
    }

    public function testEveryUploadGetsANewRandomKeyAndReadableFiles(): void
    {
        $bytes = self::plain(40, 20);
        $one = $this->keep($bytes);
        $two = $this->keep($bytes);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/D', $one->key);
        self::assertNotSame($one->key, $two->key);
        self::assertCount(4, self::storedFiles());
        self::assertSame(0o644, fileperms(self::mediaDir().'/articles/'.$one->key.'-large.webp') & 0o777, 'nginx reads as another user.');
    }

    // ---------------------------------------------------------------- AC-5

    private function assertUpright(StoredImage $image): void
    {
        foreach (['large', 'thumb'] as $size) {
            $picture = $this->picture($this->stored($image, $size));
            [$w, $h] = [imagesx($picture), imagesy($picture)];
            foreach ([[1, 1], [3, 1], [1, 3], [3, 3]] as $i => [$qx, $qy]) {
                $at = imagecolorat($picture, intdiv($w * $qx, 4), intdiv($h * $qy, 4));
                $actual = [($at >> 16) & 0xFF, ($at >> 8) & 0xFF, $at & 0xFF];
                foreach (self::CORNERS[$i] as $channel => $expected) {
                    self::assertEqualsWithDelta($expected, $actual[$channel], 45, $size.' corner '.$i.': '.implode(',', $actual));
                }
            }
        }
    }

    /** @return iterable<string, array{int}> */
    public static function orientations(): iterable
    {
        foreach (range(2, 8) as $orientation) {
            yield 'orientation '.$orientation => [$orientation];
        }
    }

    #[DataProvider('orientations')]
    public function testAJpegComesOutUpright(int $orientation): void
    {
        $image = $this->keep(self::orientedJpeg($orientation));

        self::assertSame($orientation >= 5 ? [40, 80] : [80, 40], [$image->width, $image->height]);
        $this->assertUpright($image);
    }

    /** @return iterable<string, array{string}> */
    public static function rotatedFixtures(): iterable
    {
        yield 'JPEG' => ['oriented-6.jpg'];
        yield 'WebP, EXIF chunk with the Exif prefix' => ['oriented-6.webp'];
        yield 'WebP, EXIF chunk without it' => ['oriented-6-bare-exif.webp'];
    }

    #[DataProvider('rotatedFixtures')]
    public function testOrientationSixComesOutUprightWithWidthAndHeightSwapped(string $fixture): void
    {
        $image = $this->store->keep('articles', self::FIXTURES.$fixture);

        self::assertSame([40, 80], [$image->width, $image->height]);
        $this->assertUpright($image);
    }

    /** @return iterable<string, array{string}> */
    public static function brokenExif(): iterable
    {
        $jpeg = self::plain(80, 40);
        $webp = self::webpFrame(self::storedPixels(1));
        yield 'JPEG, EXIF that is no TIFF' => [self::withSegment($jpeg, 0xE1, "Exif\0\0garbage")];
        yield 'JPEG, orientation 9' => [self::withSegment($jpeg, 0xE1, "Exif\0\0".self::tiff(9))];
        yield 'WebP, EXIF that is no TIFF' => [self::riff(self::vp8x(0x08, 80, 40), $webp, self::chunk('EXIF', 'garbage'))];
        yield 'WebP, EXIF chunk longer than the file' => [self::riff(self::vp8x(0x08, 80, 40), $webp, 'EXIF'.pack('V', 100000).'II')];
        yield 'WebP, EXIF chunk of length 0' => [self::riff(self::vp8x(0x08, 80, 40), $webp, self::chunk('EXIF', ''))];
    }

    #[DataProvider('brokenExif')]
    public function testBrokenExifMeansNoRotationAndNoError(string $bytes): void
    {
        $image = $this->keep($bytes);

        self::assertSame([80, 40], [$image->width, $image->height]);
    }

    // ---------------------------------------------------------------- AC-6

    public function testNoMetadataOfTheSourceReachesTheDisk(): void
    {
        $source = (string) file_get_contents(self::FIXTURES.'gps.jpg');
        self::assertStringContainsString('MUZBAR-SOURCE-MARKER', $source);
        $exif = exif_read_data(self::FIXTURES.'gps.jpg');
        self::assertIsArray($exif);
        self::assertArrayHasKey('GPSLatitude', $exif, 'The fixture really carries GPS.');

        $image = $this->keep($source);

        foreach (['large', 'thumb'] as $size) {
            $bytes = $this->stored($image, $size);
            foreach (['EXIF', 'XMP ', 'ICCP', 'MUZBAR-SOURCE-MARKER'] as $needle) {
                self::assertStringNotContainsString($needle, $bytes, $size);
            }
        }
    }

    public function testPhpInAJpegCommentIsNotStored(): void
    {
        $image = $this->keep(self::withSegment(self::plain(60, 40), 0xFE, '<?php system($_GET["c"]); ?>'));

        self::assertStringNotContainsString('<?php', $this->stored($image, 'large').$this->stored($image, 'thumb'));
    }

    // ---------------------------------------------------------------- AC-7

    /** @return iterable<string, array{string, string}> */
    public static function refusals(): iterable
    {
        yield 'a text file named x.jpg' => ['just some words', self::UNUSABLE];
        yield 'an SVG' => ['<?xml version="1.0"?><svg xmlns="http://www.w3.org/2000/svg" width="10" height="10"/>', self::UNUSABLE];
        yield 'a GIF' => [self::plain(10, 10, 'gif'), self::UNUSABLE];
        yield 'an animated WebP' => [(string) file_get_contents(self::FIXTURES.'animated.webp'), self::UNUSABLE];
        yield 'a PNG header without pixels, 5000x5000 (allowed size, unreadable)' => [self::pngClaiming(5000, 5000), self::UNUSABLE];
        yield '10 MiB and one byte' => [str_pad(self::plain(10, 10), 10 * 1024 * 1024 + 1, "\0"), 'The picture is too large. Use a file of at most 10 MB.'];
        yield 'a PNG header claiming 5001x5000' => [self::pngClaiming(5001, 5000), 'The picture has too many pixels. Use one of at most 25 megapixels.'];
    }

    /** Through the port's adapter, so the words are the ones the admin reads (AC-10). */
    #[DataProvider('refusals')]
    public function testARefusedFileStoresNothing(string $bytes, string $message): void
    {
        $images = new ArticleImages($this->store, $this->createStub(Connection::class));

        try {
            $images->keep(self::sourceFile($bytes, 'x.jpg'), AltText::fromString('Alt'));
            self::fail('Accepted.');
        } catch (InvalidHeaderImage $e) {
            self::assertSame($message, $e->getMessage());
        }

        self::assertSame([], self::storedFiles());
    }

    public function testExactlyTenMebibytesIsAccepted(): void
    {
        $this->keep(str_pad(self::plain(10, 10), 10 * 1024 * 1024, "\0"));

        self::assertCount(2, self::storedFiles());
    }

    public function testATransparentPngKeepsItsTransparency(): void
    {
        $png = self::canvas(40, 20);
        imagealphablending($png, false);
        imagesavealpha($png, true);
        imagefill($png, 0, 0, 127 << 24);

        $image = $this->keep(self::encodedAs($png, 'png'));

        foreach (['large', 'thumb'] as $size) {
            self::assertSame(127, (imagecolorat($this->picture($this->stored($image, $size)), 5, 5) >> 24) & 0x7F, $size);
        }
    }

    // ---------------------------------------------------------------- failure contract: full disk

    public function testAShortWriteIsAFailureAndLeavesNoPartialFile(): void
    {
        $bytes = self::plain(300, 200);
        $probe = $this->keep($bytes);
        $large = \strlen($this->stored($probe, 'large'));

        FullDisk::mount($large + 10); // the large file fits, the thumbnail is cut off
        try {
            (new MediaStore('fulldisk://media', new RecordingLogger()))->keep('articles', self::sourceFile($bytes));
            self::fail('A cut-off file was accepted.');
        } catch (\RuntimeException $e) {
            self::assertStringContainsString('could not be written', $e->getMessage());
        } finally {
            $left = FullDisk::files();
            $written = FullDisk::$writes;
            FullDisk::unmount();
        }

        self::assertSame(2, $written, 'Both writes were attempted.');
        self::assertSame([], $left);
    }

    // ---------------------------------------------------------------- article-body-images: sizeOf()

    public function testSizeOfSaysTheLargeFilesWidthAndHeight(): void
    {
        $image = $this->keep(self::plain(3000, 2000));

        self::assertSame([1600, 1067], $this->store->sizeOf('articles', $image->key));
        self::assertNull($this->store->sizeOf('article-body', $image->key), 'Only the directory asked about.');
    }

    public function testSizeOfIsNullWhenTheLargeFileIsMissing(): void
    {
        $image = $this->keep(self::plain(40, 20));
        unlink(self::mediaDir().'/articles/'.$image->key.'-large.webp');

        self::assertNull($this->store->sizeOf('articles', $image->key), 'The thumbnail is still there and is not asked.');
    }

    /** @return iterable<string, array{string}> */
    public static function noPictures(): iterable
    {
        yield 'empty' => [''];
        yield 'not an image' => ['just words'];
    }

    #[DataProvider('noPictures')]
    public function testSizeOfIsNullForAFileThatIsNoPicture(string $contents): void
    {
        $image = $this->keep(self::plain(40, 20));
        file_put_contents(self::mediaDir().'/articles/'.$image->key.'-large.webp', $contents);

        self::assertNull($this->store->sizeOf('articles', $image->key));
    }
}

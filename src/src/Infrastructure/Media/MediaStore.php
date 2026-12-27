<?php

declare(strict_types=1);

namespace App\Infrastructure\Media;

use Psr\Log\LoggerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The pictures on the media volume (ADR-0046): checks an upload, stores it as two WebP files, says
 * their URLs, deletes them. It knows GD, files and the directory name it is given, and no context.
 *
 * - **M-1: judged by content, before decoding.** The client's file name and MIME type never get here.
 * - **M-2: only our encoder's bytes are stored**, so no metadata (GPS included) survives.
 * - **M-3: a new random key per upload, and a stored file never changes**: nginx serves it `immutable`.
 *
 * nginx reads as another user than PHP writes, hence the explicit modes and never `tempnam()` (0600).
 */
final readonly class MediaStore
{
    public const int MAX_BYTES = 10 * 1024 * 1024;
    public const int MAX_PIXELS = 25_000_000;

    /** Size name (part of the file name) => longest side in pixels. */
    private const array LONGEST_SIDE = ['large' => 1600, 'thumb' => 400];

    private const int QUALITY = 80;

    public function __construct(
        #[Autowire('%app.media_dir%')]
        private string $mediaDir,
        // Autowired by name → `monolog.logger.media` (the channel in `monolog.yaml`).
        private LoggerInterface $mediaLogger,
    ) {
    }

    /**
     * Stores the picture, upright, in both sizes. The uploaded file is only read.
     *
     * Memory decides the order: a decoded bitmap is 4 bytes a pixel, so the original is freed before
     * the rotation, which needs a second bitmap and so works on the large copy (plan D5).
     *
     * @throws UnusableUpload    when the file is refused (M-1); nothing is stored
     * @throws \RuntimeException when it cannot be stored; what was written is removed again
     */
    public function keep(string $directory, string $file): StoredImage
    {
        $type = self::acceptedType($file);
        $original = self::decode($file, $type);
        $large = self::fitted($original, self::LONGEST_SIDE['large']);
        unset($original);

        $large = self::upright($large, self::orientation($file, $type));
        $thumb = self::fitted($large, self::LONGEST_SIDE['thumb']);

        $key = bin2hex(random_bytes(16));
        $this->write($directory, $key, ['large' => self::encoded($large), 'thumb' => self::encoded($thumb)]);

        return new StoredImage($key, imagesx($large), imagesy($large));
    }

    /**
     * Where nginx serves the file, from the site's root.
     *
     * @param 'large'|'thumb' $size
     */
    public function path(string $directory, string $key, string $size): string
    {
        return '/media/'.$directory.'/'.self::fileName($key, $size);
    }

    /**
     * The stored large picture's width and height, read from its header; null when the file is missing
     * or no picture.
     *
     * @return array{int, int}|null
     */
    public function sizeOf(string $directory, string $key): ?array
    {
        $header = @getimagesize($this->mediaDir.'/'.$directory.'/'.self::fileName($key, 'large'));

        return false !== $header ? [$header[0], $header[1]] : null;
    }

    /** Best effort and never throws: what is left behind is swept. A missing file is what we want. */
    public function discard(string $directory, string $key): void
    {
        $undeletable = array_filter(
            self::fileNames($key),
            fn (string $name): bool => !$this->delete($directory, $name),
        );

        if ([] !== $undeletable) {
            $this->mediaLogger->warning('media files not deleted', [
                'directory' => $directory,
                'files' => array_values($undeletable),
            ]);
        }
    }

    /**
     * The files of ours in a directory; any other name is not listed, so it is never deleted. A
     * missing directory has none.
     *
     * @return array<string, array{key: string, modifiedAt: int}> by file name
     */
    public function files(string $directory): array
    {
        $path = $this->mediaDir.'/'.$directory;

        if (!is_dir($path)) {
            return [];
        }

        $names = @scandir($path);

        if (false === $names) {
            throw new \RuntimeException(\sprintf('The media directory "%s" cannot be read.', $directory));
        }

        $files = [];

        foreach ($names as $name) {
            if (1 !== preg_match('/^([0-9a-f]{32})-(?:large|thumb)\.webp$/D', $name, $match)) {
                continue;
            }

            $modifiedAt = @filemtime($path.'/'.$name);

            // Gone since the scan: discarded by a request.
            if (false !== $modifiedAt) {
                $files[$name] = ['key' => $match[1], 'modifiedAt' => $modifiedAt];
            }
        }

        return $files;
    }

    /** @return list<string> the names both files of a key have */
    public static function fileNames(string $key): array
    {
        return array_map(static fn (string $size): string => self::fileName($key, $size), array_keys(self::LONGEST_SIDE));
    }

    /** False when the file is still there afterwards. */
    public function delete(string $directory, string $name): bool
    {
        $path = $this->mediaDir.'/'.$directory.'/'.$name;

        return @unlink($path) || !file_exists($path);
    }

    private static function fileName(string $key, string $size): string
    {
        return $key.'-'.$size.'.webp';
    }

    /**
     * M-1, on the header only: nothing is decoded before every check has passed.
     *
     * @return \IMAGETYPE_JPEG|\IMAGETYPE_PNG|\IMAGETYPE_WEBP
     */
    private static function acceptedType(string $file): int
    {
        $bytes = @filesize($file);

        // PHP's own limit normally answers first; this one also holds where it is set otherwise.
        if (false !== $bytes && $bytes > self::MAX_BYTES) {
            throw UnusableUpload::tooLarge();
        }

        $header = @getimagesize($file);

        if (false === $header || $header[0] < 1 || $header[1] < 1) {
            throw UnusableUpload::unusable();
        }

        [$width, $height, $type] = $header;

        if (\IMAGETYPE_JPEG !== $type && \IMAGETYPE_PNG !== $type && \IMAGETYPE_WEBP !== $type) {
            throw UnusableUpload::unusable();
        }

        if ($width * $height > self::MAX_PIXELS) {
            throw UnusableUpload::tooManyPixels();
        }

        return $type;
    }

    /**
     * `@`: with debug on, GD's warning about a broken file would be an exception, where prod gets
     * `false`. An animated WebP is `false` too; an animated PNG gives its still image.
     *
     * @param \IMAGETYPE_JPEG|\IMAGETYPE_PNG|\IMAGETYPE_WEBP $type
     */
    private static function decode(string $file, int $type): \GdImage
    {
        $image = match ($type) {
            \IMAGETYPE_JPEG => @imagecreatefromjpeg($file),
            \IMAGETYPE_PNG => @imagecreatefrompng($file),
            \IMAGETYPE_WEBP => @imagecreatefromwebp($file),
        };

        return false !== $image ? $image : throw UnusableUpload::unusable();
    }

    /**
     * A copy whose longest side is at most `$longestSide`; never enlarged. Not `imagescale()`, which
     * aliases at large reductions.
     */
    private static function fitted(\GdImage $image, int $longestSide): \GdImage
    {
        [$width, $height] = [imagesx($image), imagesy($image)];
        $scale = min(1, $longestSide / max($width, $height));
        $newWidth = max(1, (int) round($width * $scale));
        $newHeight = max(1, (int) round($height * $scale));

        $copy = imagecreatetruecolor($newWidth, $newHeight);

        if (false === $copy) {
            throw new \RuntimeException('GD could not create an image.');
        }

        self::keepAlpha($copy);

        if (!imagecopyresampled($copy, $image, 0, 0, 0, 0, $newWidth, $newHeight, $width, $height)) {
            throw new \RuntimeException('GD could not resize an image.');
        }

        return $copy;
    }

    private static function keepAlpha(\GdImage $image): void
    {
        imagealphablending($image, false);
        imagesavealpha($image, true);
    }

    /** Turns the picture as its EXIF orientation says. `imagerotate()` turns counter-clockwise. */
    private static function upright(\GdImage $image, int $orientation): \GdImage
    {
        $angle = match ($orientation) {
            3 => 180,
            5, 6 => 270,
            7, 8 => 90,
            default => 0,
        };

        if (0 !== $angle) {
            $image = imagerotate($image, $angle, 0);

            if (false === $image) {
                throw new \RuntimeException('GD could not rotate an image.');
            }

            self::keepAlpha($image);
        }

        // The mirrored ones: 5 and 7 are 6 and 8 seen in a mirror.
        if (\in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, 4 === $orientation ? \IMG_FLIP_VERTICAL : \IMG_FLIP_HORIZONTAL);
        }

        return $image;
    }

    /**
     * The EXIF orientation, 1–8. Anything missing, broken or unexpected is 1: upright as it is.
     *
     * @param \IMAGETYPE_JPEG|\IMAGETYPE_PNG|\IMAGETYPE_WEBP $type
     */
    private static function orientation(string $file, int $type): int
    {
        $exif = match ($type) {
            \IMAGETYPE_JPEG => @exif_read_data($file),
            \IMAGETYPE_WEBP => self::webpExif($file),
            \IMAGETYPE_PNG => false, // phones do not write it
        };
        $orientation = $exif['Orientation'] ?? 1;

        return \is_int($orientation) && $orientation >= 1 && $orientation <= 8 ? $orientation : 1;
    }

    /**
     * PHP reads no EXIF from a WebP, but the `EXIF` chunk is a TIFF block, which it does read. So the
     * RIFF chunks are walked: a 4-letter name, a little-endian length, the data, a pad byte if odd.
     *
     * @return array<mixed>|false
     */
    private static function webpExif(string $file): array|false
    {
        $source = @fopen($file, 'r');
        $left = @filesize($file);

        if (false === $source || false === $left) {
            return false;
        }

        fseek($source, 12); // "RIFF", length, "WEBP": `getimagesize()` has seen them
        $left -= 12;

        while ($left > 8) {
            $chunk = unpack('a4name/Vlength', (string) fread($source, 8));
            $left -= 8;

            if (false === $chunk || !\is_int($chunk['length']) || $chunk['length'] < 1 || $chunk['length'] > $left) {
                return false;
            }

            if ('EXIF' === $chunk['name']) {
                $exif = fopen('php://memory', 'w+');

                if (false === $exif) {
                    return false;
                }

                // Some writers keep the prefix a JPEG needs here; `exif_read_data()` refuses it.
                $data = (string) fread($source, $chunk['length']);
                fwrite($exif, str_starts_with($data, "Exif\0\0") ? substr($data, 6) : $data);
                rewind($exif);

                return @exif_read_data($exif);
            }

            $padded = $chunk['length'] + $chunk['length'] % 2;
            fseek($source, $padded, \SEEK_CUR);
            $left -= $padded;
        }

        return false;
    }

    /** Into memory: `imagewebp($image, $path)` returns `true` on a full disk and leaves a cut-off file. */
    private static function encoded(\GdImage $image): string
    {
        ob_start();
        $encoded = @imagewebp($image, null, self::QUALITY);
        $bytes = (string) ob_get_clean();

        return $encoded && '' !== $bytes ? $bytes : throw new \RuntimeException('GD could not encode an image.');
    }

    /** @param array<string, string> $contents size => bytes */
    private function write(string $directory, string $key, array $contents): void
    {
        $path = $this->mediaDir.'/'.$directory;

        if (!is_dir($path) && @mkdir($path, 0o755, true)) {
            @chmod($path, 0o755); // whatever the umask
        }

        foreach ($contents as $size => $bytes) {
            $file = $path.'/'.self::fileName($key, $size);

            // A short write is a full disk.
            if (\strlen($bytes) !== @file_put_contents($file, $bytes) || !@chmod($file, 0o644)) {
                $this->discard($directory, $key);

                throw new \RuntimeException(\sprintf('A picture could not be written to the media directory "%s": volume missing, read-only or full.', $directory));
            }
        }
    }
}

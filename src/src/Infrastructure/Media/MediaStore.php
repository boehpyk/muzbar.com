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
     * Stores the picture in both sizes. The uploaded file is only read.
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

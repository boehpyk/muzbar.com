<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * DAMA rolls back Postgres, not files: empties `var/media-test/` (the `when@test` media directory) in
 * `setUp()` and `tearDown()`. Everything a media test writes, its uploaded sources included, lives
 * under it (AC-27). The directory itself is left removed.
 */
trait ClearsMediaDir
{
    private static function mediaDir(): string
    {
        return \dirname(__DIR__, 2).'/var/media-test';
    }

    private function clearMediaDir(): void
    {
        self::removeTree(self::mediaDir());
    }

    private static function removeTree(string $path): void
    {
        if (is_link($path) || is_file($path)) {
            unlink($path);

            return;
        }
        if (!is_dir($path)) {
            return;
        }
        foreach (array_diff((array) scandir($path), ['.', '..']) as $name) {
            self::removeTree($path.'/'.$name);
        }
        rmdir($path);
    }

    /** A scratch input file under `var/media-test/_src/`, which no owner claims. */
    private static function sourceFile(string $bytes, string $name = 'upload'): string
    {
        $dir = self::mediaDir().'/_src';
        if (!is_dir($dir)) {
            mkdir($dir, 0o755, true);
        }
        $path = $dir.'/'.bin2hex(random_bytes(6)).'-'.$name;
        file_put_contents($path, $bytes);

        return $path;
    }

    /** @return list<string> every stored file, relative to the media directory, `_src` apart */
    private static function storedFiles(string $directory = 'articles'): array
    {
        $files = array_values(array_diff(is_dir(self::mediaDir().'/'.$directory) ? (array) scandir(self::mediaDir().'/'.$directory) : [], ['.', '..']));

        return array_map(strval(...), $files);
    }

    /** @return list<string> the two file names of a key, sorted */
    private static function filesOf(string $key): array
    {
        return [$key.'-large.webp', $key.'-thumb.webp'];
    }
}

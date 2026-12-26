<?php

declare(strict_types=1);

namespace App\Tests\Support;

/**
 * Place photos for tests: rows written as `ServiceProviderPhotosType` stores them, files where the
 * adapter puts them. Use with `ClearsMediaDir`, in a class with a `$db` DBAL connection.
 */
trait PlacePhotoRows
{
    private static function newKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    /**
     * The row only, `version` untouched unless `$bump` (another request's save).
     *
     * @param list<string> $keys cover first
     */
    private function writePhotos(string $placeId, array $keys, bool $bump = false, int $width = 800, int $height = 600): void
    {
        $this->db->executeStatement('UPDATE directory_service_provider SET photos = ?, version = version + ? WHERE id = ?', [
            json_encode(array_map(static fn (string $key): array => ['key' => $key, 'width' => $width, 'height' => $height], $keys), \JSON_THROW_ON_ERROR),
            $bump ? 1 : 0,
            $placeId,
        ]);
    }

    private static function writeFiles(string ...$keys): void
    {
        $dir = self::mediaDir().'/places';
        if (!is_dir($dir)) {
            mkdir($dir, 0o755, true);
        }
        foreach ($keys as $key) {
            foreach (self::filesOf($key) as $name) {
                file_put_contents($dir.'/'.$name, 'x');
            }
        }
    }

    /** @return list<string> the keys, cover first; each has its two files */
    private function givePhotos(string $placeId, int $count, int $width = 800, int $height = 600): array
    {
        $keys = [];
        for ($i = 0; $i < $count; ++$i) {
            $keys[] = self::newKey();
        }
        self::writeFiles(...$keys);
        $this->writePhotos($placeId, $keys, width: $width, height: $height);

        return $keys;
    }

    /** @return list<string> the keys the row names, cover first */
    private function keysOf(string $placeId): array
    {
        $json = $this->db->fetchOne('SELECT photos FROM directory_service_provider WHERE id = ?', [$placeId]);
        self::assertIsString($json);
        /** @var list<array{key: string}> $photos */
        $photos = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        return array_column($photos, 'key');
    }

    private function versionOf(string $placeId): int
    {
        $version = $this->db->fetchOne('SELECT version FROM directory_service_provider WHERE id = ?', [$placeId]);
        self::assertIsInt($version);

        return $version;
    }

    /** @return list<string> the file names exactly these keys should have, sorted */
    private static function filesFor(string ...$keys): array
    {
        $files = [];
        foreach ($keys as $key) {
            array_push($files, ...self::filesOf($key));
        }
        sort($files);

        return $files;
    }

    /** @return list<string> */
    private static function placeFiles(): array
    {
        clearstatcache();

        return self::storedFiles('places');
    }
}

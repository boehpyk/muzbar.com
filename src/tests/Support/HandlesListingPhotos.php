<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Tests\Factory\ListingFactory;

/**
 * Listing photos for tests: rows written as `ListingPhotosType` stores them, files where the adapter
 * puts them. Use with `ClearsMediaDir`, in a class with a `$db` DBAL connection.
 */
trait HandlesListingPhotos
{
    private static function newKey(): string
    {
        return bin2hex(random_bytes(16));
    }

    /** A listing in one of the five states the spec names. */
    private static function inState(ListingFactory $factory, string $state): ListingFactory
    {
        return match ($state) {
            'draft' => $factory,
            'published' => $factory->published(),
            'expired' => $factory->published(ListingFactory::defaultPublishedAt()->modify('-40 days')),
            'withdrawn' => $factory->withdrawn(),
            'taken_down' => $factory->takenDown(),
            default => throw new \LogicException($state),
        };
    }

    /** @return iterable<string, array{string}> */
    public static function states(): iterable
    {
        foreach (['draft', 'published', 'expired', 'withdrawn', 'taken_down'] as $state) {
            yield $state => [$state];
        }
    }

    /** @param list<string> $keys cover first */
    private function writeKeys(string $listingId, array $keys, int $width = 1600, int $height = 1200): void
    {
        $this->db->executeStatement('UPDATE listing_listing SET photos = ? WHERE id = ?', [
            json_encode(array_map(static fn (string $key): array => ['key' => $key, 'width' => $width, 'height' => $height], $keys), \JSON_THROW_ON_ERROR),
            $listingId,
        ]);
    }

    private static function writeFiles(string ...$keys): void
    {
        $dir = self::mediaDir().'/listings';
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
    private function givePhotos(string $listingId, int $count): array
    {
        $keys = [];
        for ($i = 0; $i < $count; ++$i) {
            $keys[] = self::newKey();
        }
        self::writeFiles(...$keys);
        $this->writeKeys($listingId, $keys);

        return $keys;
    }

    /** @return list<string> the keys the row names, cover first */
    private function keysOf(string $listingId): array
    {
        $json = $this->db->fetchOne('SELECT photos FROM listing_listing WHERE id = ?', [$listingId]);
        self::assertIsString($json);
        /** @var list<array{key: string}> $photos */
        $photos = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        return array_column($photos, 'key');
    }

    /** @return list<string> the file names that exactly these keys should have, sorted */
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
    private static function listingFiles(): array
    {
        clearstatcache();

        return self::storedFiles('listings');
    }
}

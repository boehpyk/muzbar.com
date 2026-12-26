<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Tests\Factory\DirectoryFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use Symfony\Component\DomCrawler\Crawler;

/**
 * For the page tests of place photos, on top of `PlacePhotoRows`. Use with `ClearsMediaDir`, in a
 * `WebTestCase` with `$db` and `$client`.
 */
trait ShowsPlacePhotos
{
    use PlacePhotoRows;

    private static function placeIn(DirectoryFactory $factory, string $state): DirectoryFactory
    {
        return match ($state) {
            'draft' => $factory,
            'published' => $factory->published(),
            'withdrawn' => $factory->withdrawn(),
            'taken_down' => $factory->takenDown(),
            default => throw new \LogicException($state),
        };
    }

    /** @return list<string> the statements of a successful GET that touch places */
    private function placeStatements(string $path): array
    {
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);
        QueryRecordingStatement::install($pdo);
        try {
            $this->client->request('GET', $path);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }
        self::assertResponseIsSuccessful();

        return array_values(array_filter($sql, static fn (string $s): bool => str_contains($s, 'directory_service_provider')));
    }

    /** @return list<string> */
    private static function sources(Crawler $images): array
    {
        return $images->each(static fn (Crawler $i): string => (string) $i->attr('src'));
    }
}

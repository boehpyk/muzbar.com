<?php

declare(strict_types=1);

namespace App\Tests\Integration\Directory;

use App\Tests\Factory\DirectoryFactory;
use App\Tests\Support\ClearsMediaDir;
use App\Tests\Support\PlacePhotoRows;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Tester\CommandTester;

/** place-photos AC-23: `muzbar:media:sweep`, as wired, over the real table. */
final class PlacePhotoSweepTest extends KernelTestCase
{
    use ClearsMediaDir;
    use PlacePhotoRows;

    private Connection $db;

    protected function setUp(): void
    {
        $this->clearMediaDir();
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
    }

    protected function tearDown(): void
    {
        $this->clearMediaDir();
        parent::tearDown();
    }

    public function testPlacePhotosAreKeptInEveryStateAndOnlyOldOrphansGo(): void
    {
        $keys = [];
        $draft = DirectoryFactory::new();
        foreach ([$draft, $draft->published(), $draft->withdrawn(), $draft->takenDown()] as $factory) {
            array_push($keys, ...$this->givePhotos($factory->create()->id()->toString(), 2));
        }
        $young = self::newKey();
        $old = self::newKey();
        self::writeFiles($young, $old);
        foreach (self::placeFiles() as $name) {
            $days = match (true) {
                str_starts_with($name, $young) => 6,
                str_starts_with($name, $old) => 8,
                default => 400,
            };
            touch(self::mediaDir().'/places/'.$name, time() - $days * 86400);
        }
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('muzbar:media:sweep'));

        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('places: kept 18, deleted 2, missing 0', $tester->getDisplay());
        self::assertStringContainsString('articles:', $tester->getDisplay());
        self::assertStringContainsString('listings:', $tester->getDisplay());
        self::assertSame(self::filesFor($young, ...$keys), self::placeFiles());
    }
}

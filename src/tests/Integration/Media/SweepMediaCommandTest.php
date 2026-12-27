<?php

declare(strict_types=1);

namespace App\Tests\Integration\Media;

use App\Infrastructure\Media\MediaReferences;
use App\Infrastructure\Media\MediaStore;
use App\Infrastructure\Media\SweepMediaCommand;
use App\Tests\Factory\ArticleFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Fixture\FrozenClock;
use App\Tests\Fixture\RecordingLogger;
use App\Tests\Support\ClearsMediaDir;
use App\Tests\Support\HandlesListingPhotos;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Application as ConsoleApplication;
use Symfony\Component\Console\Tester\ApplicationTester;
use Symfony\Component\Console\Tester\CommandTester;

/** article-header-image AC-19, AC-20 (M-5); listing-photos AC-23. Ages are set with `touch()` against a frozen clock. */
final class SweepMediaCommandTest extends KernelTestCase
{
    use ClearsMediaDir;
    use HandlesListingPhotos;

    private Connection $db;

    private const string NOW = '2027-01-10T12:00:00+00:00';
    private const int WEEK = 7 * 86400;

    private RecordingLogger $logger;

    protected function setUp(): void
    {
        $this->clearMediaDir();
        $this->logger = new RecordingLogger();
    }

    protected function tearDown(): void
    {
        $this->clearMediaDir();
        parent::tearDown();
    }

    private static function key(string $hex): string
    {
        return str_repeat($hex, 32);
    }

    private static function put(string $directory, string $name, int $age, ?int $now = null): void
    {
        $dir = self::mediaDir().'/'.$directory;
        if (!is_dir($dir)) {
            mkdir($dir, 0o755, true);
        }
        file_put_contents($dir.'/'.$name, 'x');
        touch($dir.'/'.$name, ($now ?? (new \DateTimeImmutable(self::NOW))->getTimestamp()) - $age);
    }

    private static function putBoth(string $directory, string $hex, int $age): void
    {
        foreach (self::filesOf(self::key($hex)) as $name) {
            self::put($directory, $name, $age);
        }
    }

    /** @param list<string>|\Throwable $keys */
    private static function owner(string $directory, array|\Throwable $keys): MediaReferences
    {
        return new class($directory, $keys) implements MediaReferences {
            /** @param list<string>|\Throwable $keys */
            public function __construct(private string $directory, private array|\Throwable $keys)
            {
            }

            public function directory(): string
            {
                return $this->directory;
            }

            public function keysInUse(): array
            {
                return \is_array($this->keys) ? $this->keys : throw $this->keys;
            }
        };
    }

    private function command(MediaReferences ...$owners): SweepMediaCommand
    {
        return new SweepMediaCommand(
            new MediaStore(self::mediaDir(), $this->logger),
            $owners,
            new FrozenClock(new \DateTimeImmutable(self::NOW)),
            $this->logger,
        );
    }

    /** @return list<string> every file under the media directory */
    private static function everyFile(): array
    {
        $files = glob(self::mediaDir().'/*/*');
        self::assertIsArray($files);

        return $files;
    }

    private function fixture(): void
    {
        self::putBoth('articles', 'a', self::WEEK + 1); // orphan, one second too old
        self::putBoth('articles', 'b', self::WEEK);     // orphan, exactly 7 days
        self::putBoth('articles', 'c', 400 * 86400);    // referenced
        self::put('articles', self::key('d').'-large.webp', 100); // referenced, thumbnail missing
        self::put('articles', 'notes.txt', 400 * 86400);
        self::put('articles', self::key('e').'-original.webp', 400 * 86400);
        self::put('unclaimed', self::key('f').'-large.webp', 400 * 86400);
    }

    public function testDeletesOnlyUnreferencedFilesOlderThanSevenDaysAndLogsOneLine(): void
    {
        $this->fixture();
        $before = self::everyFile();

        $tester = new CommandTester($this->command(self::owner('articles', [self::key('c'), self::key('d')])));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        $gone = array_map(basename(...), array_values(array_diff($before, self::everyFile())));
        self::assertSame(self::filesOf(self::key('a')), $gone);
        self::assertSame(1, $this->logger->count());
        self::assertSame(
            ['kept' => 5, 'deleted' => 2, 'missing' => 1],
            $this->report($this->logger)['articles'] ?? null,
        );
    }

    /** @return array<string, mixed> */
    private function report(RecordingLogger $logger): array
    {
        $directories = $logger->last()['context']['directories'] ?? null;
        self::assertIsArray($directories);

        return array_combine(array_map(strval(...), array_keys($directories)), $directories);
    }

    public function testADryRunDeletesNothingAndReportsTheSameNumbers(): void
    {
        $this->fixture();
        $before = self::everyFile();
        $owner = self::owner('articles', [self::key('c'), self::key('d')]);

        $dry = new CommandTester($this->command($owner));
        $dry->execute(['--dry-run' => true]);
        $dryReport = $this->report($this->logger);
        self::assertSame($before, self::everyFile());

        $real = new CommandTester($this->command($owner));
        $real->execute([]);

        self::assertSame($dryReport, $this->report($this->logger));
        self::assertStringContainsString('kept 5, deleted 2, missing 1', $dry->getDisplay());
        self::assertStringContainsString('kept 5, deleted 2, missing 1', $real->getDisplay());
    }

    /** @return iterable<string, array{bool, \Throwable|null}> */
    public static function unsafeOwners(): iterable
    {
        $down = new \RuntimeException('database down');
        yield 'the second owner throws' => [false, $down];
        yield 'the first owner throws' => [true, $down];
        yield 'the second owner is empty with files due' => [false, null];
        yield 'the first owner is empty with files due' => [true, null];
    }

    /** A null failure means an empty list. */
    #[DataProvider('unsafeOwners')]
    public function testDeletesNothingAnywhereWhenOneOwnerCannotBeTrusted(bool $badFirst, ?\Throwable $failure): void
    {
        self::putBoth('articles', 'a', self::WEEK * 2);
        // The throwing owner has nothing due, so a swallowed exception would let the other's go.
        if (null === $failure) {
            self::putBoth('gallery', 'b', self::WEEK * 2);
        }
        $good = self::owner('articles', [self::key('c')]);
        $bad = self::owner('gallery', $failure ?? []);
        $before = self::everyFile();

        $application = new ConsoleApplication();
        $application->setAutoExit(false);
        $application->addCommand($this->command(...($badFirst ? [$bad, $good] : [$good, $bad])));
        $tester = new ApplicationTester($application);
        $status = $tester->run(['command' => 'muzbar:media:sweep']);

        self::assertNotSame(0, $status);
        self::assertSame($before, self::everyFile());
    }

    public function testAnEmptyListWithNothingDueIsNotAFailure(): void
    {
        self::putBoth('articles', 'a', 100);

        $tester = new CommandTester($this->command(self::owner('articles', [])));

        self::assertSame(0, $tester->execute([]));
        self::assertCount(2, self::everyFile());
    }

    public function testTwoOwnersOfOneDirectoryAreRefused(): void
    {
        self::putBoth('articles', 'a', self::WEEK * 2);
        $tester = new CommandTester($this->command(self::owner('articles', [self::key('b')]), self::owner('articles', [self::key('c')])));

        try {
            $tester->execute([]);
            self::fail('Accepted.');
        } catch (\LogicException) {
        }

        self::assertCount(2, self::everyFile());
    }

    /**
     * The command as wired: the real `ArticleImages` over the real table, the real clock and the real
     * log channel.
     */
    public function testFromTheContainerEveryArticlesPictureIsKeptWhateverItsStatus(): void
    {
        self::bootKernel();
        ArticleFactory::new()->illustrated(self::key('1'))->create();
        ArticleFactory::new()->published()->illustrated(self::key('2'))->create();
        ArticleFactory::new()->unpublished()->illustrated(self::key('3'))->create();
        foreach (['1', '2', '3', '4'] as $hex) {
            foreach (self::filesOf(self::key($hex)) as $name) {
                self::put('articles', $name, 30 * 86400, time());
            }
        }
        $log = self::getContainer()->getParameter('kernel.logs_dir');
        $log .= '/test.log';
        clearstatcache();
        $offset = is_file($log) ? (int) filesize($log) : 0;

        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('muzbar:media:sweep'));
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('articles: kept 6, deleted 2, missing 0', $tester->getDisplay());
        self::assertCount(6, self::storedFiles());
        self::assertSame([], array_intersect(self::filesOf(self::key('4')), self::storedFiles()));
        self::assertSame(1, substr_count((string) file_get_contents($log, false, null, $offset), 'media sweep run'), 'The line reaches the log although nothing failed.');
    }

    /** article-body-images AC-20 (M-6): nothing claims `article-body`, so nothing in it is ever deleted. */
    public function testBodyPicturesNoArticleNamesSurviveTheSweepThatDeletesAHeaderImageOrphan(): void
    {
        $this->boot();
        ArticleFactory::new()->illustrated(self::key('1'))->create();
        foreach (['articles' => ['1', '2'], 'article-body' => ['3', '4']] as $directory => $keys) {
            foreach ($keys as $hex) {
                foreach (self::filesOf(self::key($hex)) as $name) {
                    self::put($directory, $name, 400 * 86400, time());
                }
            }
        }

        $tester = $this->wiredSweep();
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('articles: kept 2, deleted 2, missing 0', $tester->getDisplay());
        self::assertSame(self::filesOf(self::key('1')), self::storedFiles());
        self::assertSame(
            [...self::filesOf(self::key('3')), ...self::filesOf(self::key('4'))],
            self::storedFiles('article-body'),
        );
    }

    private function boot(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
    }

    private function wiredSweep(): CommandTester
    {
        self::assertNotNull(self::$kernel);

        return new CommandTester((new Application(self::$kernel))->find('muzbar:media:sweep'));
    }

    public function testListingPhotosAreSweptBesideArticlesAndKeptInEveryState(): void
    {
        $this->boot();
        ArticleFactory::new()->illustrated(self::key('1'))->create();
        foreach (self::filesOf(self::key('1')) as $name) {
            self::put('articles', $name, 30 * 86400, time());
        }
        $keys = [];
        foreach (self::states() as [$state]) {
            array_push($keys, ...$this->givePhotos(self::inState(ListingFactory::new(), $state)->create()->id()->toString(), 2));
        }
        $young = self::newKey();
        $old = self::newKey();
        self::writeFiles($young, $old);
        foreach (self::listingFiles() as $name) {
            touch(self::mediaDir().'/listings/'.$name, time() - (str_starts_with($name, $young) ? 86400 : 400 * 86400));
        }

        $tester = $this->wiredSweep();
        $tester->execute([]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('articles: kept 2, deleted 0, missing 0', $tester->getDisplay());
        self::assertMatchesRegularExpression('/listings: kept \d+, deleted 2, missing 0/', $tester->getDisplay());
        self::assertSame(self::filesFor($young, ...$keys), self::listingFiles());
    }

    public function testAMalformedPhotoStopsTheSweepSoNothingIsDeleted(): void
    {
        $this->boot();
        $id = ListingFactory::createOne()->id()->toString();
        $this->db->executeStatement("UPDATE listing_listing SET photos = '[{\"width\": 1}]' WHERE id = ?", [$id]);
        $orphan = self::newKey();
        self::writeFiles($orphan);
        foreach (self::listingFiles() as $name) {
            touch(self::mediaDir().'/listings/'.$name, time() - 30 * 86400);
        }

        try {
            self::assertNotSame(0, $this->wiredSweep()->execute([]));
        } catch (\UnexpectedValueException) {
        }

        self::assertSame(self::filesFor($orphan), self::listingFiles());
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Integration\Editorial;

use App\Application\Editorial\Command\SetHeaderImage;
use App\Application\Editorial\Handler\SetHeaderImageHandler;
use App\Domain\Editorial\Entity\Article;
use App\Domain\Editorial\Port\ArticleRepository;
use App\Domain\Editorial\ValueObject\AltText;
use App\Infrastructure\Editorial\Media\ArticleImages;
use App\Infrastructure\Media\MediaStore;
use App\Tests\Factory\ArticleFactory;
use App\Tests\Fixture\RecordingLogger;
use App\Tests\Support\BuildsImages;
use App\Tests\Support\ClearsMediaDir;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** article-header-image AC-18, first half: a save that throws, over real files. */
final class HeaderImageFailureOrderTest extends KernelTestCase
{
    use BuildsImages;
    use ClearsMediaDir;

    protected function setUp(): void
    {
        $this->clearMediaDir();
    }

    protected function tearDown(): void
    {
        $this->clearMediaDir();
        parent::tearDown();
    }

    public function testAFailedSaveLeavesTheOldFilesAndAtMostTwoOrphans(): void
    {
        self::bootKernel();
        $connection = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $connection);
        $images = new ArticleImages(new MediaStore(self::mediaDir(), new RecordingLogger()), $connection);
        $old = $images->keep(self::sourceFile(self::plain(40, 20)), AltText::fromString('Old'));
        $article = ArticleFactory::new()->create();
        $article->illustrate($old);

        $repository = $this->createStub(ArticleRepository::class);
        $repository->method('find')->willReturn($article);
        $repository->method('save')->willReturnCallback(static function (Article $a): void {
            throw new \RuntimeException('database gone');
        });

        try {
            (new SetHeaderImageHandler($repository, $images))(new SetHeaderImage($article->id()->toString(), self::sourceFile(self::plain(30, 20)), 'New'));
            self::fail('The failure must propagate.');
        } catch (\RuntimeException $e) {
            self::assertSame('database gone', $e->getMessage());
        }

        $files = self::storedFiles();
        self::assertSame([], array_diff(self::filesOf($old->key()), $files), 'The old files are still there.');
        self::assertCount(4, $files, 'The new pair is left for the sweep, and nothing more.');
        self::assertNull($connection->fetchOne('SELECT header_image FROM editorial_article'), 'The stored article is unchanged.');
    }
}

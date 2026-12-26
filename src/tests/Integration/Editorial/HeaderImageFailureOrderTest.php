<?php

declare(strict_types=1);

namespace App\Tests\Integration\Editorial;

use App\Application\Editorial\Command\SetHeaderImage;
use App\Application\Editorial\Handler\SetHeaderImageHandler;
use App\Domain\Editorial\Entity\Article;
use App\Domain\Editorial\Exception\InvalidHeaderImage;
use App\Domain\Editorial\Port\ArticleRepository;
use App\Domain\Editorial\ValueObject\AltText;
use App\Domain\Editorial\ValueObject\ArticleId;
use App\Infrastructure\Editorial\Media\ArticleImages;
use App\Infrastructure\Editorial\Persistence\Doctrine\DoctrineArticleRepository;
use App\Infrastructure\Media\MediaStore;
use App\Tests\Factory\ArticleFactory;
use App\Tests\Fixture\RecordingLogger;
use App\Tests\Support\BuildsImages;
use App\Tests\Support\ClearsMediaDir;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** article-header-image AC-18, first half, and M-4: failed saves and lost races, over real files and rows. */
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

    public function testAFailedSaveLeavesTheRowTheOldFilesAndAtMostTwoOrphans(): void
    {
        [$connection, $real, $images] = $this->services();
        $old = $images->keep(self::sourceFile(self::plain(40, 20)), AltText::fromString('Old'));
        $article = ArticleFactory::new()->illustrated($old->key(), 'Old', $old->width(), $old->height())->create();

        // Only the save that names the new picture fails; any other write reaches the real row, so a
        // handler that cleared the old picture first would be seen below.
        $repository = $this->createStub(ArticleRepository::class);
        $repository->method('find')->willReturnCallback($real->find(...));
        $repository->method('save')->willReturnCallback(static function (Article $a) use ($real, $old): void {
            if (null !== $a->headerImage() && $old->key() !== $a->headerImage()->key()) {
                throw new \RuntimeException('database gone');
            }
            $real->save($a);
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
        self::assertSame([$old->key(), 'Old'], self::storedKeyAndAlt($connection), 'The stored article is unchanged.');
    }

    /** M-4: an alt-text change that lost the race must not name the discarded picture again. */
    #[TestWith([true])]
    #[TestWith([false])]
    public function testAnAltTextChangeDoesNotBringBackAPictureReplacedOrRemovedMeanwhile(bool $replaced): void
    {
        [$connection, $real, $images] = $this->services();
        $key = str_repeat('a', 32);
        $newKey = str_repeat('b', 32);
        $id = ArticleFactory::new()->illustrated($key, 'Old')->create()->id()->toString();

        // The other request commits between this one's `find()` and its write.
        $repository = $this->createStub(ArticleRepository::class);
        $repository->method('find')->willReturnCallback(static function (ArticleId $articleId) use ($real, $connection, $replaced, $newKey): ?Article {
            $article = $real->find($articleId);
            $connection->executeStatement('UPDATE editorial_article SET header_image = ?', [
                $replaced ? '{"key":"'.$newKey.'","width":10,"height":10,"alt":"Theirs"}' : null,
            ]);

            return $article;
        });
        $repository->method('save')->willReturnCallback($real->save(...));
        $repository->method('redescribeHeaderImage')->willReturnCallback($real->redescribeHeaderImage(...));

        try {
            (new SetHeaderImageHandler($repository, $images))(new SetHeaderImage($id, null, 'Mine'));
            self::fail('Refused.');
        } catch (InvalidHeaderImage) {
        }

        self::assertSame($replaced ? [$newKey, 'Theirs'] : [null, null], self::storedKeyAndAlt($connection));
    }

    public function testAnAltTextChangeIsStoredOnItsArticle(): void
    {
        [$connection, $real, $images] = $this->services();
        $key = str_repeat('a', 32);
        $id = ArticleFactory::new()->illustrated($key, 'Old')->create()->id()->toString();
        ArticleFactory::new()->illustrated(str_repeat('b', 32), 'Other')->create();

        (new SetHeaderImageHandler($real, $images))(new SetHeaderImage($id, null, 'New'));

        self::assertSame(
            [$key => 'New', str_repeat('b', 32) => 'Other'],
            $connection->fetchAllKeyValue("SELECT header_image->>'key', header_image->>'alt' FROM editorial_article ORDER BY 1"),
        );
    }

    /** @return array{Connection, DoctrineArticleRepository, ArticleImages} */
    private function services(): array
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $connection = $em->getConnection();

        return [$connection, new DoctrineArticleRepository($em), new ArticleImages(new MediaStore(self::mediaDir(), new RecordingLogger()), $connection)];
    }

    /** @return list<mixed> */
    private static function storedKeyAndAlt(Connection $connection): array
    {
        $row = $connection->fetchNumeric("SELECT header_image->>'key', header_image->>'alt' FROM editorial_article");

        return false === $row ? [] : $row;
    }
}

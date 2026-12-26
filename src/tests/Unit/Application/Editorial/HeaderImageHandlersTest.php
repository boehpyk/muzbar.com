<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Editorial;

use App\Application\Editorial\Command\DeleteArticle;
use App\Application\Editorial\Command\RemoveHeaderImage;
use App\Application\Editorial\Command\SetHeaderImage;
use App\Application\Editorial\Handler\DeleteArticleHandler;
use App\Application\Editorial\Handler\RemoveHeaderImageHandler;
use App\Application\Editorial\Handler\SetHeaderImageHandler;
use App\Domain\Editorial\Entity\Article;
use App\Domain\Editorial\Exception\ArticleNotDeletable;
use App\Domain\Editorial\Exception\ArticleNotFound;
use App\Domain\Editorial\Exception\InvalidAltText;
use App\Domain\Editorial\Exception\InvalidHeaderImage;
use App\Domain\Editorial\Port\ArticleRepository;
use App\Domain\Editorial\Port\HeaderImages;
use App\Domain\Editorial\ValueObject\AltText;
use App\Domain\Editorial\ValueObject\ArticleId;
use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Domain\Editorial\ValueObject\ArticleLede;
use App\Domain\Editorial\ValueObject\ArticleSlug;
use App\Domain\Editorial\ValueObject\ArticleText;
use App\Domain\Editorial\ValueObject\ArticleTitle;
use App\Domain\Editorial\ValueObject\HeaderImage;
use App\Domain\Editorial\ValueObject\Subjects;
use PHPUnit\Framework\TestCase;

/**
 * article-header-image M-4: the order of calls between the files port and the repository. Both
 * doubles write into one log.
 */
final class HeaderImageHandlersTest extends TestCase
{
    private const string ID = '0193a000-0000-7000-8000-000000000001';

    /** @var list<string> */
    private array $log = [];
    private Article $article;
    private ArticleRepository $articles;
    private HeaderImages $images;
    private ?\Throwable $keepFails = null;
    private ?\Throwable $saveFails = null;
    private bool $pictureChangedMeanwhile = false;

    protected function setUp(): void
    {
        $this->article = Article::draft(
            ArticleId::fromString(self::ID),
            ArticleKind::News,
            ArticleTitle::fromString('Title'),
            ArticleSlug::fromString('store'),
            ArticleLede::fromString('Lede.'),
            ArticleText::fromString('Text.'),
            Subjects::none(),
        );

        $this->articles = $this->createStub(ArticleRepository::class);
        $this->articles->method('find')->willReturnCallback(fn (ArticleId $id): ?Article => self::ID === $id->toString() ? $this->article : null);
        $this->articles->method('save')->willReturnCallback(function (Article $a): void {
            $this->log[] = 'save '.($a->headerImage()?->key()[0] ?? 'none');
            if (null !== $this->saveFails) {
                throw $this->saveFails;
            }
        });
        $this->articles->method('redescribeHeaderImage')->willReturnCallback(function (ArticleId $id, HeaderImage $image): bool {
            $this->log[] = 'redescribe '.$image->key()[0].' '.$image->alt()->toString();

            return !$this->pictureChangedMeanwhile;
        });
        $this->articles->method('remove')->willReturnCallback(function (): void {
            $this->log[] = 'remove';
        });

        $this->images = $this->createStub(HeaderImages::class);
        $this->images->method('keep')->willReturnCallback(function (string $file, AltText $alt): HeaderImage {
            $this->log[] = 'keep';
            if (null !== $this->keepFails) {
                throw $this->keepFails;
            }

            return self::image('b', $alt->toString());
        });
        $this->images->method('discard')->willReturnCallback(function (HeaderImage $image): void {
            $this->log[] = 'discard '.$image->key()[0];
        });
    }

    private static function image(string $hex, string $alt = 'Old'): HeaderImage
    {
        return HeaderImage::of(str_repeat($hex, 32), 100, 50, AltText::fromString($alt));
    }

    private function set(?string $file, string $alt = 'New'): void
    {
        (new SetHeaderImageHandler($this->articles, $this->images))(new SetHeaderImage(self::ID, $file, $alt));
    }

    public function testAFirstPictureIsStoredThenSaved(): void
    {
        $this->set('/tmp/x');

        self::assertSame(['keep', 'save b'], $this->log);
    }

    public function testAReplacementStoresThenSavesThenDiscardsTheOldOne(): void
    {
        $this->article->illustrate(self::image('a'));

        $this->set('/tmp/x');

        self::assertSame(['keep', 'save b', 'discard a'], $this->log);
    }

    public function testAnAltTextOnlyChangeKeepsTheKeyAndDiscardsNothing(): void
    {
        $this->article->illustrate(self::image('a'));

        $this->set(null);

        self::assertSame(['redescribe a New'], $this->log);
    }

    public function testAnAltTextForAPictureChangedMeanwhileIsRefused(): void
    {
        $this->article->illustrate(self::image('a'));
        $this->pictureChangedMeanwhile = true;

        try {
            $this->set(null);
            self::fail('Refused.');
        } catch (InvalidHeaderImage $e) {
            self::assertSame('The picture was changed or removed in the meantime. Check it and try again.', $e->getMessage());
        }

        self::assertSame(['redescribe a New'], $this->log);
    }

    public function testAFailedSaveDiscardsNothing(): void
    {
        $this->article->illustrate(self::image('a'));
        $this->saveFails = new \RuntimeException('database gone');

        try {
            $this->set('/tmp/x');
            self::fail('The failure must propagate.');
        } catch (\RuntimeException) {
        }

        self::assertSame(['keep', 'save b'], $this->log);
    }

    public function testARefusedFileSavesAndDiscardsNothing(): void
    {
        $this->article->illustrate(self::image('a'));
        $this->keepFails = InvalidHeaderImage::unusable();

        try {
            $this->set('/tmp/x');
            self::fail('Refused.');
        } catch (InvalidHeaderImage) {
        }

        self::assertSame(['keep'], $this->log);
        self::assertSame(str_repeat('a', 32), $this->article->headerImage()?->key());
    }

    public function testABlankAltTextIsRefusedBeforeTheFileIsStored(): void
    {
        try {
            $this->set('/tmp/x', ' ');
            self::fail('Refused.');
        } catch (InvalidAltText) {
        }

        self::assertSame([], $this->log);
    }

    public function testNoFileAndNoCurrentPictureIsRefused(): void
    {
        $this->expectException(InvalidHeaderImage::class);
        $this->expectExceptionMessage('Choose a picture.');

        $this->set(null);
    }

    public function testRemoveSavesThenDiscardsAndARepeatIsANoOp(): void
    {
        $this->article->illustrate(self::image('a'));
        $remove = new RemoveHeaderImageHandler($this->articles, $this->images);

        $remove(new RemoveHeaderImage(self::ID));
        $remove(new RemoveHeaderImage(self::ID));

        self::assertSame(['save none', 'discard a'], $this->log);
    }

    public function testDeletingADraftRemovesTheRowThenDiscards(): void
    {
        $this->article->illustrate(self::image('a'));

        (new DeleteArticleHandler($this->articles, $this->images))(new DeleteArticle(self::ID));

        self::assertSame(['remove', 'discard a'], $this->log);
    }

    public function testARefusedDeleteDiscardsNothing(): void
    {
        $this->article->illustrate(self::image('a'));
        $this->article->publish(new \DateTimeImmutable('2026-12-01T10:00:00+00:00'));

        try {
            (new DeleteArticleHandler($this->articles, $this->images))(new DeleteArticle(self::ID));
            self::fail('Refused.');
        } catch (ArticleNotDeletable) {
        }

        self::assertSame([], $this->log);
    }

    public function testAnUnknownOrMalformedIdIsNotFoundAndStoresNothing(): void
    {
        foreach (['0193a000-0000-7000-8000-00000000dead', 'nonsense'] as $id) {
            try {
                (new SetHeaderImageHandler($this->articles, $this->images))(new SetHeaderImage($id, '/tmp/x', 'Alt'));
                self::fail('Not found.');
            } catch (ArticleNotFound) {
            }
        }

        self::assertSame([], $this->log);
    }
}

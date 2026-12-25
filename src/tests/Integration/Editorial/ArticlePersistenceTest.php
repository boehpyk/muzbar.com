<?php

declare(strict_types=1);

namespace App\Tests\Integration\Editorial;

use App\Domain\Editorial\Entity\Article;
use App\Domain\Editorial\Exception\ArticleSlugTaken;
use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Domain\Editorial\ValueObject\ArticleLede;
use App\Domain\Editorial\ValueObject\ArticleSlug;
use App\Domain\Editorial\ValueObject\ArticleStatus;
use App\Domain\Editorial\ValueObject\ArticleText;
use App\Domain\Editorial\ValueObject\ArticleTitle;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\GearModelId;
use App\Domain\Editorial\ValueObject\Subjects;
use App\Infrastructure\Editorial\Persistence\Doctrine\DoctrineArticleRepository;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * The mapping round trip (editorial-articles T9): save → an empty identity map → load gives back the
 * same article, and `uniq_editorial_article_kind_slug` keeps E-6 — unique per kind, not globally.
 */
final class ArticlePersistenceTest extends KernelTestCase
{
    private EntityManagerInterface $em;
    private DoctrineArticleRepository $repository;

    protected function setUp(): void
    {
        self::bootKernel();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $this->em = $em;
        $this->repository = new DoctrineArticleRepository($em);
    }

    public function testAnArticleReloadsFromAnEmptyIdentityMapWithEveryValue(): void
    {
        $text = "## Öppning\n\n\tDoors open at **10:00** — välkommen.\r\nSee [the map](https://www.openstreetmap.org/).";
        $article = $this->article(ArticleKind::News, 'fender-store', $text);
        $article->publish(new \DateTimeImmutable('2026-12-20 10:00:00+00:00'));
        $this->repository->save($article);
        $id = $article->id();

        $this->em->clear();
        $loaded = $this->repository->find($id);

        self::assertNotNull($loaded);
        self::assertNotSame($article, $loaded);
        self::assertTrue($loaded->id()->equals($id));
        self::assertSame(ArticleKind::News, $loaded->kind());
        self::assertSame('Fender opens a Göteborg store', $loaded->title()->toString());
        self::assertSame('fender-store', $loaded->slug()->toString());
        self::assertSame('The first Fender-run shop in Scandinavia.', $loaded->lede()->toString());
        self::assertSame($text, $loaded->text()->toString());
        self::assertEquals($article->subjects(), $loaded->subjects());
        $stored = $this->em->getConnection()->fetchOne('SELECT subjects::text FROM editorial_article');
        self::assertIsString($stored);
        self::assertJsonStringEqualsJsonString(
            '{"brands": ["0193a000-0000-7000-8000-0000000000b2", "0193a000-0000-7000-8000-0000000000b1"], "models": ["0193a000-0000-7000-8000-0000000000c1"]}',
            $stored,
            'The keys are a storage format.',
        );
        self::assertSame(ArticleStatus::Published, $loaded->status());
        self::assertEquals(new \DateTimeImmutable('2026-12-20 10:00:00+00:00'), $loaded->publishedAt());
    }

    public function testADraftReloadsWithNoPublishedAt(): void
    {
        $article = $this->article(ArticleKind::Brand, 'fender', 'Body.');
        $this->repository->save($article);

        $this->em->clear();
        $loaded = $this->repository->find($article->id());

        self::assertNotNull($loaded);
        self::assertSame(ArticleStatus::Draft, $loaded->status());
        self::assertNull($loaded->publishedAt());
    }

    public function testTheSameSlugIsFreeInAnotherKindAndRefusedInTheSameKind(): void
    {
        $this->repository->save($this->article(ArticleKind::News, 'store', 'One.'));
        $this->repository->save($this->article(ArticleKind::Brand, 'store', 'Two.'));

        self::assertTrue($this->repository->isSlugTaken(ArticleKind::News, ArticleSlug::fromString('store'), null));
        self::assertFalse($this->repository->isSlugTaken(ArticleKind::Model, ArticleSlug::fromString('store'), null));

        $this->expectException(ArticleSlugTaken::class);
        $this->repository->save($this->article(ArticleKind::News, 'store', 'Three.'));
    }

    private function article(ArticleKind $kind, string $slug, string $text): Article
    {
        return Article::draft(
            $this->repository->nextIdentity(),
            $kind,
            ArticleTitle::fromString('Fender opens a Göteborg store'),
            ArticleSlug::fromString($slug),
            ArticleLede::fromString('The first Fender-run shop in Scandinavia.'),
            ArticleText::fromString($text),
            Subjects::of(
                [GearBrandId::fromString('0193a000-0000-7000-8000-0000000000b2'), GearBrandId::fromString('0193a000-0000-7000-8000-0000000000b1')],
                [GearModelId::fromString('0193a000-0000-7000-8000-0000000000c1')],
            ),
        );
    }
}

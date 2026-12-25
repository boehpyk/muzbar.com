<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Editorial\Entity;

use App\Domain\Editorial\Entity\Article;
use App\Domain\Editorial\Exception\ArticleNotDeletable;
use App\Domain\Editorial\Exception\ArticleNotPublished;
use App\Domain\Editorial\Exception\ArticleSlugFrozen;
use App\Domain\Editorial\ValueObject\ArticleId;
use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Domain\Editorial\ValueObject\ArticleLede;
use App\Domain\Editorial\ValueObject\ArticleSlug;
use App\Domain\Editorial\ValueObject\ArticleStatus;
use App\Domain\Editorial\ValueObject\ArticleText;
use App\Domain\Editorial\ValueObject\ArticleTitle;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\Subjects;
use PHPUnit\Framework\TestCase;

/** editorial-articles AC-6 … AC-11: draft, lifecycle, first-published, revise, slug freeze, delete guard. */
final class ArticleTest extends TestCase
{
    private const string ID = '0193a000-0000-7000-8000-0000000000a1';

    private function draft(ArticleKind $kind = ArticleKind::News): Article
    {
        return Article::draft(
            ArticleId::fromString(self::ID),
            $kind,
            ArticleTitle::fromString('Fender opens a store'),
            ArticleSlug::fromString('fender-store'),
            ArticleLede::fromString('The first shop.'),
            ArticleText::fromString('## Opening'),
            Subjects::none(),
        );
    }

    private function revise(Article $article, string $slug, string $title = 'New title'): void
    {
        $article->revise(
            ArticleTitle::fromString($title),
            ArticleSlug::fromString($slug),
            ArticleLede::fromString('New lede.'),
            ArticleText::fromString('New text'),
            Subjects::of([GearBrandId::fromString('0193a000-0000-7000-8000-0000000000b1')], []),
        );
    }

    private function t(string $when): \DateTimeImmutable
    {
        return new \DateTimeImmutable($when);
    }

    public function testADraftCarriesItsValuesIsADraftAndWasNeverPublished(): void
    {
        $article = $this->draft(ArticleKind::Brand);

        self::assertSame(self::ID, $article->id()->toString());
        self::assertSame(ArticleKind::Brand, $article->kind());
        self::assertSame('Fender opens a store', $article->title()->toString());
        self::assertSame('fender-store', $article->slug()->toString());
        self::assertSame('The first shop.', $article->lede()->toString());
        self::assertSame('## Opening', $article->text()->toString());
        self::assertSame(ArticleStatus::Draft, $article->status());
        self::assertNull($article->publishedAt());
        self::assertFalse($article->wasEverPublished());
    }

    public function testPublishingADraftMakesItPublishedAtTheGivenInstant(): void
    {
        $article = $this->draft();
        $article->publish($this->t('2026-12-01 10:00:00'));

        self::assertSame(ArticleStatus::Published, $article->status());
        self::assertEquals($this->t('2026-12-01 10:00:00'), $article->publishedAt());
        self::assertTrue($article->wasEverPublished());
    }

    public function testPublishingAPublishedArticleIsANoOp(): void
    {
        $article = $this->draft();
        $article->publish($this->t('2026-12-01 10:00:00'));
        $article->publish($this->t('2026-12-02 10:00:00'));

        self::assertSame(ArticleStatus::Published, $article->status());
        self::assertEquals($this->t('2026-12-01 10:00:00'), $article->publishedAt());
    }

    public function testUnpublishingAPublishedArticleMakesItUnpublishedAndKeepsItsDate(): void
    {
        $article = $this->draft();
        $article->publish($this->t('2026-12-01 10:00:00'));
        $article->unpublish();

        self::assertSame(ArticleStatus::Unpublished, $article->status());
        self::assertEquals($this->t('2026-12-01 10:00:00'), $article->publishedAt());
    }

    public function testUnpublishingAnUnpublishedArticleIsANoOp(): void
    {
        $article = $this->draft();
        $article->publish($this->t('2026-12-01 10:00:00'));
        $article->unpublish();
        $article->unpublish();

        self::assertSame(ArticleStatus::Unpublished, $article->status());
    }

    public function testUnpublishingADraftIsRefusedAndChangesNothing(): void
    {
        $article = $this->draft();

        try {
            $article->unpublish();
            self::fail('Expected ArticleNotPublished.');
        } catch (ArticleNotPublished) {
            self::assertSame(ArticleStatus::Draft, $article->status());
            self::assertNull($article->publishedAt());
        }
    }

    public function testRepublishingKeepsTheFirstPublishedInstant(): void
    {
        $article = $this->draft();
        $article->publish($this->t('2026-12-01 10:00:00'));
        $article->unpublish();
        $article->publish($this->t('2026-12-09 10:00:00'));

        self::assertSame(ArticleStatus::Published, $article->status());
        self::assertEquals($this->t('2026-12-01 10:00:00'), $article->publishedAt());
    }

    public function testReviseReplacesAllFourFieldsOnADraftAndKeepsKindStatusAndDate(): void
    {
        $article = $this->draft(ArticleKind::Model);
        $this->revise($article, 'other-slug');

        self::assertSame('New title', $article->title()->toString());
        self::assertSame('other-slug', $article->slug()->toString());
        self::assertSame('New lede.', $article->lede()->toString());
        self::assertSame('New text', $article->text()->toString());
        self::assertSame(ArticleKind::Model, $article->kind());
        self::assertSame(ArticleStatus::Draft, $article->status());
        self::assertNull($article->publishedAt());
    }

    public function testRevisingAPublishedArticleWithTheSameSlugSucceedsAndKeepsStatusAndDate(): void
    {
        $article = $this->draft();
        $article->publish($this->t('2026-12-01 10:00:00'));
        $this->revise($article, 'fender-store');

        self::assertSame('New title', $article->title()->toString());
        self::assertSame(ArticleStatus::Published, $article->status());
        self::assertEquals($this->t('2026-12-01 10:00:00'), $article->publishedAt());
    }

    public function testRevisingAnUnpublishedArticleWithTheSameSlugSucceeds(): void
    {
        $article = $this->draft();
        $article->publish($this->t('2026-12-01 10:00:00'));
        $article->unpublish();
        $this->revise($article, 'FENDER-STORE');

        self::assertSame('New title', $article->title()->toString());
        self::assertSame(ArticleStatus::Unpublished, $article->status());
    }

    public function testANewSlugOnAPublishedArticleIsRefusedBeforeAnythingIsAssigned(): void
    {
        $article = $this->draft();
        $article->publish($this->t('2026-12-01 10:00:00'));

        $this->assertSlugFrozen($article);
    }

    public function testANewSlugOnAnUnpublishedArticleIsStillRefusedBecauseItWasEverPublished(): void
    {
        $article = $this->draft();
        $article->publish($this->t('2026-12-01 10:00:00'));
        $article->unpublish();

        $this->assertSlugFrozen($article);
    }

    private function assertSlugFrozen(Article $article): void
    {
        try {
            $this->revise($article, 'another-slug');
            self::fail('Expected ArticleSlugFrozen.');
        } catch (ArticleSlugFrozen $e) {
            self::assertSame('The address is fixed once an article has been published.', $e->getMessage());
            self::assertSame('fender-store', $article->slug()->toString());
            self::assertSame('Fender opens a store', $article->title()->toString());
            self::assertSame('The first shop.', $article->lede()->toString());
            self::assertSame('## Opening', $article->text()->toString());
            self::assertTrue($article->subjects()->isEmpty(), 'Subjects were assigned before E-10 was checked.');
        }
    }

    public function testADraftMayChangeItsSlugFreely(): void
    {
        $article = $this->draft();
        $this->revise($article, 'first-change');
        $this->revise($article, 'second-change');

        self::assertSame('second-change', $article->slug()->toString());
    }

    public function testARevisePutsNewSubjectsOnAnArticleInEveryStatus(): void
    {
        $article = $this->draft();
        foreach (['draft', 'published', 'unpublished'] as $status) {
            match ($status) {
                'draft' => null,
                'published' => $article->publish($this->t('2026-12-01 10:00:00')),
                'unpublished' => $article->unpublish(),
            };
            $this->revise($article, 'fender-store');
            self::assertCount(1, $article->subjects()->brands(), $status);

            $article->revise($article->title(), $article->slug(), $article->lede(), $article->text(), Subjects::none());
            self::assertTrue($article->subjects()->isEmpty(), $status);
            self::assertSame($status, $article->status()->value);
        }
    }

    public function testADraftIsDeletable(): void
    {
        $this->draft()->assertDeletable();

        $this->addToAssertionCount(1);
    }

    public function testAPublishedArticleIsNotDeletable(): void
    {
        $article = $this->draft();
        $article->publish($this->t('2026-12-01 10:00:00'));

        $this->expectException(ArticleNotDeletable::class);

        $article->assertDeletable();
    }

    public function testAnUnpublishedArticleIsNotDeletable(): void
    {
        $article = $this->draft();
        $article->publish($this->t('2026-12-01 10:00:00'));
        $article->unpublish();

        $this->expectException(ArticleNotDeletable::class);

        $article->assertDeletable();
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Editorial\Entity;

use App\Domain\Editorial\Entity\Article;
use App\Domain\Editorial\ValueObject\AltText;
use App\Domain\Editorial\ValueObject\ArticleId;
use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Domain\Editorial\ValueObject\ArticleLede;
use App\Domain\Editorial\ValueObject\ArticleSlug;
use App\Domain\Editorial\ValueObject\ArticleStatus;
use App\Domain\Editorial\ValueObject\ArticleText;
use App\Domain\Editorial\ValueObject\ArticleTitle;
use App\Domain\Editorial\ValueObject\HeaderImage;
use App\Domain\Editorial\ValueObject\Subjects;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** article-header-image AC-3 (E-15). */
final class ArticleHeaderImageTest extends TestCase
{
    /** @return iterable<string, array{ArticleStatus}> */
    public static function statuses(): iterable
    {
        foreach (ArticleStatus::cases() as $status) {
            yield $status->name => [$status];
        }
    }

    #[DataProvider('statuses')]
    public function testIllustrateSetsAndReplacesAndRemoveClearsWithoutTouchingTheLifecycle(ArticleStatus $status): void
    {
        $article = self::article($status);
        $state = static fn (): array => [$article->status(), $article->slug()->toString(), $article->publishedAt()];
        $before = $state();
        $first = self::image('a');
        $second = self::image('b');

        $article->removeHeaderImage();
        self::assertNull($article->headerImage(), 'Removing without a picture is a no-op.');
        $article->illustrate($first);
        self::assertSame($first, $article->headerImage());
        $article->illustrate($second);
        self::assertSame($second, $article->headerImage());
        $article->removeHeaderImage();
        self::assertNull($article->headerImage());

        self::assertEquals($before, $state());
        self::assertSame($status, $article->status());
    }

    #[DataProvider('statuses')]
    public function testReviseKeepsThePicture(ArticleStatus $status): void
    {
        $article = self::article($status);
        $image = self::image('a');
        $article->illustrate($image);

        $article->revise(ArticleTitle::fromString('New title'), ArticleSlug::fromString('store'), ArticleLede::fromString('New lede.'), ArticleText::fromString('New text.'), Subjects::none());

        self::assertSame($image, $article->headerImage());
    }

    private static function image(string $hex): HeaderImage
    {
        return HeaderImage::of(str_repeat($hex, 32), 100, 50, AltText::fromString('A red guitar'));
    }

    private static function article(ArticleStatus $status): Article
    {
        $article = Article::draft(
            ArticleId::fromString('0193a000-0000-7000-8000-000000000001'),
            ArticleKind::News,
            ArticleTitle::fromString('Title'),
            ArticleSlug::fromString('store'),
            ArticleLede::fromString('Lede.'),
            ArticleText::fromString('Text.'),
            Subjects::none(),
        );
        if (ArticleStatus::Draft !== $status) {
            $article->publish(new \DateTimeImmutable('2026-12-01T10:00:00+00:00'));
        }
        if (ArticleStatus::Unpublished === $status) {
            $article->unpublish();
        }

        return $article;
    }
}

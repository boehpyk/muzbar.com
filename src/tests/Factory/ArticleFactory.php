<?php

declare(strict_types=1);

namespace App\Tests\Factory;

use App\Domain\Editorial\Entity\Article;
use App\Domain\Editorial\ValueObject\AltText;
use App\Domain\Editorial\ValueObject\ArticleId;
use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Domain\Editorial\ValueObject\ArticleLede;
use App\Domain\Editorial\ValueObject\ArticleSlug;
use App\Domain\Editorial\ValueObject\ArticleText;
use App\Domain\Editorial\ValueObject\ArticleTitle;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\GearModelId;
use App\Domain\Editorial\ValueObject\HeaderImage;
use App\Domain\Editorial\ValueObject\Subjects;
use Symfony\Component\Uid\Uuid;
use Zenstruck\Foundry\Persistence\PersistentObjectFactory;

/**
 * Builds `Article` aggregates through `Article::draft()` — the only door the aggregate has — and
 * moves them through `publish()` / `unpublish()`, so the lifecycle rules apply to a fixture too.
 * Foundry persists with a plain `persist` + `flush`, the two calls `DoctrineArticleRepository::save()`
 * makes (`editorial_article` has no unmapped part). Defaults are a News draft with a random slug (the
 * `(kind, slug)` index would otherwise refuse the second fixture); dates are relative to the real
 * now, never a calendar date (listing-expiry's lesson).
 *
 * @extends PersistentObjectFactory<Article>
 */
final class ArticleFactory extends PersistentObjectFactory
{
    public static function class(): string
    {
        return Article::class;
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaults(): array
    {
        return [
            'id' => ArticleId::fromString(Uuid::v7()->toRfc4122()),
            'kind' => ArticleKind::News,
            'title' => ArticleTitle::fromString('Fender opens a Gothenburg store'),
            'slug' => ArticleSlug::fromString('a-'.bin2hex(random_bytes(6))),
            'lede' => ArticleLede::fromString('The first Fender-run shop in Scandinavia opens on Saturday.'),
            'text' => ArticleText::fromString("## Opening day\n\nDoors open at **10:00**."),
            'subjects' => Subjects::none(),
        ];
    }

    protected function initialize(): static
    {
        return $this->instantiateWith(static function (array $attributes): Article {
            /** @var ArticleId $id */
            $id = $attributes['id'];
            /** @var ArticleKind $kind */
            $kind = $attributes['kind'];
            /** @var ArticleTitle $title */
            $title = $attributes['title'];
            /** @var ArticleSlug $slug */
            $slug = $attributes['slug'];
            /** @var ArticleLede $lede */
            $lede = $attributes['lede'];
            /** @var ArticleText $text */
            $text = $attributes['text'];

            /** @var Subjects $subjects */
            $subjects = $attributes['subjects'];

            return Article::draft($id, $kind, $title, $slug, $lede, $text, $subjects);
        });
    }

    public function ofKind(ArticleKind $kind): static
    {
        return $this->with(['kind' => $kind]);
    }

    public function titled(string $title): static
    {
        return $this->with(['title' => ArticleTitle::fromString($title)]);
    }

    public function slugged(string $slug): static
    {
        return $this->with(['slug' => ArticleSlug::fromString($slug)]);
    }

    /**
     * Any ids: the factory does not check that the gear exists.
     *
     * @param list<string> $brandIds
     * @param list<string> $modelIds
     */
    public function about(array $brandIds, array $modelIds = []): static
    {
        return $this->with(['subjects' => Subjects::of(array_map(GearBrandId::fromString(...), $brandIds), array_map(GearModelId::fromString(...), $modelIds))]);
    }

    public function ledeOf(string $lede): static
    {
        return $this->with(['lede' => ArticleLede::fromString($lede)]);
    }

    public function withText(string $text): static
    {
        return $this->with(['text' => ArticleText::fromString($text)]);
    }

    /** A header image row value only: no file is written. */
    public function illustrated(string $key, string $alt = 'A red guitar', int $width = 1600, int $height = 1067): static
    {
        return $this->afterInstantiate(static function (Article $article) use ($key, $alt, $width, $height): void {
            $article->illustrate(HeaderImage::of($key, $width, $height, AltText::fromString($alt)));
        });
    }

    /** Published at `$at` (default: an hour ago, whole seconds, UTC). */
    public function published(?\DateTimeImmutable $at = null): static
    {
        return $this->afterInstantiate(static function (Article $article) use ($at): void {
            $article->publish($at ?? new \DateTimeImmutable('@'.(time() - 3600)));
        });
    }

    /** Published at `$at` (default: an hour ago), then unpublished. */
    public function unpublished(?\DateTimeImmutable $at = null): static
    {
        return $this->published($at)->afterInstantiate(static function (Article $article): void {
            $article->unpublish();
        });
    }
}

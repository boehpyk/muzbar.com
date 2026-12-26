<?php

declare(strict_types=1);

namespace App\Tests\Fixture;

use App\Domain\Editorial\Entity\Article;
use App\Domain\Editorial\Port\ArticleRepository;
use App\Domain\Editorial\ValueObject\ArticleId;
use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Domain\Editorial\ValueObject\ArticleSlug;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\GearModelId;
use App\Domain\Editorial\ValueObject\HeaderImage;

/**
 * Delegates to the real repository, but its pre-check lies once: `isSlugTaken()` runs the
 * interloper (a second admin's insert, raw DBAL on the same connection) and then answers "free". The
 * handler therefore goes on to `save()`, and the real unique index `(kind, slug)` is what refuses
 * (editorial-articles AC-15).
 */
final class RacingArticleRepository implements ArticleRepository
{
    private bool $fired = false;

    /**
     * @param \Closure(): void $interloper
     */
    public function __construct(
        private readonly ArticleRepository $inner,
        private readonly \Closure $interloper,
    ) {
    }

    public function nextIdentity(): ArticleId
    {
        return $this->inner->nextIdentity();
    }

    public function find(ArticleId $id): ?Article
    {
        return $this->inner->find($id);
    }

    public function isSlugTaken(ArticleKind $kind, ArticleSlug $slug, ?ArticleId $except): bool
    {
        if (!$this->fired) {
            $this->fired = true;
            ($this->interloper)();
        }

        // The lie: the pre-check saw the slug free, though the interloper has just taken it.
        return false;
    }

    public function anyAboutBrand(GearBrandId $id): bool
    {
        return $this->inner->anyAboutBrand($id);
    }

    public function anyAboutModel(GearModelId $id): bool
    {
        return $this->inner->anyAboutModel($id);
    }

    public function save(Article $article): void
    {
        $this->inner->save($article);
    }

    public function redescribeHeaderImage(ArticleId $id, HeaderImage $image): bool
    {
        return $this->inner->redescribeHeaderImage($id, $image);
    }

    public function remove(Article $article): void
    {
        $this->inner->remove($article);
    }
}

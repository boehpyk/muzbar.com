<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Port;

use App\Domain\Editorial\Entity\Article;
use App\Domain\Editorial\Exception\ArticleSlugTaken;
use App\Domain\Editorial\ValueObject\ArticleId;
use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Domain\Editorial\ValueObject\ArticleSlug;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\GearModelId;
use App\Domain\Editorial\ValueObject\HeaderImage;

/**
 * The collection of articles. No lock and no `holdSteady()`: Editorial reads no other context's
 * fact, and one admin writes (ADR-0041 decision 8).
 */
interface ArticleRepository
{
    /** Mints the identity for an article that does not exist yet (UUIDv7 in the adapter). */
    public function nextIdentity(): ArticleId;

    /** Null for an unknown id. */
    public function find(ArticleId $id): ?Article;

    /**
     * E-6's pre-check: does another article of this kind — any status — hold this slug? `$except`
     * is the article being revised. A courtesy that keeps the common refusal clean; the unique index
     * is the guarantee (see `save()`).
     */
    public function isSlugTaken(ArticleKind $kind, ArticleSlug $slug, ?ArticleId $except): bool;

    /** G-7's fact: is this brand itself a subject of any article, whatever its status? */
    public function anyAboutBrand(GearBrandId $id): bool;

    /** G-7's fact for a model. */
    public function anyAboutModel(GearModelId $id): bool;

    /**
     * Persists the aggregate, new or changed, in one flush.
     *
     * @throws ArticleSlugTaken when the `(kind, slug)` unique index refuses the write — a race the
     *                          pre-check lost. The EntityManager is closed afterwards: the caller
     *                          must not read through it again in this request.
     */
    public function save(Article $article): void;

    /**
     * Stores a new alt text for the article's current picture — only while the stored row still names
     * `$image`'s key (M-4): a plain `save()` could bring back a key whose files are already discarded.
     * An `Article` loaded earlier does not see the change.
     *
     * @return bool false, with nothing written, when the picture was replaced or removed, or the
     *              article deleted, in the meantime
     */
    public function redescribeHeaderImage(ArticleId $id, HeaderImage $image): bool;

    /** Deletes the article. The caller has asked `assertDeletable()` first (E-11). */
    public function remove(Article $article): void;
}

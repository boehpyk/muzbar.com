<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Persistence\Doctrine;

use App\Domain\Editorial\Entity\Article;
use App\Domain\Editorial\Exception\ArticleSlugTaken;
use App\Domain\Editorial\Port\ArticleRepository;
use App\Domain\Editorial\ValueObject\ArticleId;
use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Domain\Editorial\ValueObject\ArticleSlug;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\GearModelId;
use App\Domain\Editorial\ValueObject\HeaderImage;
use App\Infrastructure\Editorial\Persistence\Doctrine\Type\ArticleIdType;
use App\Infrastructure\Editorial\Persistence\Doctrine\Type\ArticleSlugType;
use App\Infrastructure\Editorial\Persistence\Doctrine\Type\HeaderImageType;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The `Article` aggregate's adapter (ADR-0007: implements the port, no `ServiceEntityRepository`).
 * A plain flush: no `version`, no lock (ADR-0041 decision 8). `redescribeHeaderImage()` is the one
 * compare-and-set, because there a lost race would name deleted files.
 *
 * `save()` is `DoctrineCategoryRepository::save()`'s shape: the unique index on `(kind, slug)` is
 * E-6's guarantee, so a race lost there is the same `ArticleSlugTaken` the handler's pre-check
 * throws. The EntityManager is **closed** after it, so the controller re-renders from
 * `DbalArticles`, never through the EM.
 */
final readonly class DoctrineArticleRepository implements ArticleRepository
{
    public function __construct(
        private EntityManagerInterface $entityManager,
    ) {
    }

    public function nextIdentity(): ArticleId
    {
        return ArticleId::fromString(Uuid::v7()->toRfc4122());
    }

    public function find(ArticleId $id): ?Article
    {
        return $this->entityManager->find(Article::class, $id);
    }

    public function isSlugTaken(ArticleKind $kind, ArticleSlug $slug, ?ArticleId $except): bool
    {
        // Every status (E-6): a draft holds its slug and an unpublished article's URL stays reserved.
        // The cast: PostgreSQL cannot infer a type for a parameter it only ever sees compared with NULL.
        return (bool) $this->entityManager->getConnection()->fetchOne(
            'SELECT EXISTS (
                SELECT 1 FROM editorial_article
                WHERE kind = :kind
                  AND slug = :slug
                  AND (CAST(:except AS uuid) IS NULL OR id <> CAST(:except AS uuid))
            )',
            ['kind' => $kind->value, 'slug' => $slug, 'except' => $except],
            ['slug' => ArticleSlugType::NAME, 'except' => ArticleIdType::NAME],
        );
    }

    public function anyAboutBrand(GearBrandId $id): bool
    {
        return $this->anyAbout('brands', $id->toString());
    }

    public function anyAboutModel(GearModelId $id): bool
    {
        return $this->anyAbout('models', $id->toString());
    }

    /**
     * Every status (G-7): a draft's subject counts too. `@>`, never jsonb's `?`, which PDO reads as a
     * placeholder.
     *
     * @param 'brands'|'models' $part
     */
    private function anyAbout(string $part, string $id): bool
    {
        return (bool) $this->entityManager->getConnection()->fetchOne(
            "SELECT EXISTS (SELECT 1 FROM editorial_article WHERE subjects->'{$part}' @> to_jsonb(CAST(:id AS text)))",
            ['id' => $id],
        );
    }

    public function save(Article $article): void
    {
        $this->entityManager->persist($article);

        try {
            $this->entityManager->flush();
        } catch (UniqueConstraintViolationException $e) {
            // `uniq_editorial_article_kind_slug` is the only unique constraint besides the primary
            // key, and a UUIDv7 collision is not a case worth a branch. The EM is closed now.
            throw ArticleSlugTaken::in($article->kind(), $article->slug(), $e);
        }
    }

    public function redescribeHeaderImage(ArticleId $id, HeaderImage $image): bool
    {
        return 1 === (int) $this->entityManager->getConnection()->executeStatement(
            "UPDATE editorial_article SET header_image = :image WHERE id = :id AND header_image->>'key' = :key",
            ['image' => $image, 'id' => $id, 'key' => $image->key()],
            ['image' => HeaderImageType::NAME, 'id' => ArticleIdType::NAME],
        );
    }

    public function remove(Article $article): void
    {
        $this->entityManager->remove($article);
        $this->entityManager->flush();
    }
}

<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Persistence\Doctrine;

use App\Domain\Editorial\Exception\InvalidArticleId;
use App\Domain\Editorial\ValueObject\ArticleId;
use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Domain\Editorial\ValueObject\ArticleSlug;
use App\Domain\Editorial\ValueObject\ArticleStatus;
use App\Domain\Editorial\ValueObject\HeaderImage;
use App\Domain\Editorial\ValueObject\Subjects;
use App\Infrastructure\Editorial\Persistence\Doctrine\Type\HeaderImageType;
use App\Infrastructure\Editorial\Persistence\Doctrine\Type\SubjectsType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Types\Types;

/**
 * Articles as the pages read them (ADR-0041 decision 7). A read model with no port, the `DbalPlaces`
 * shape: only controllers consume it, and it goes through DBAL — so a GET never loads an aggregate
 * it could flush, and **the admin pages still render after a unique violation has closed the
 * EntityManager** (decision 4). Every method is one statement.
 *
 * - **`findPublished()` and `published()` are the public reads.** `status = 'published'` and the
 *   kind are filtered **in SQL** (E-12): a draft, an unpublished article and another section's
 *   article are the same `null`, for everyone, admins included.
 * - **`forAdmin()` and `findForAdmin()` read every status** — the admin's own view.
 *
 * ponytail: no index for the section lists — a few hundred rows are a seq scan cheaper than a plan.
 * Add `(kind, status, published_at DESC)` when a section passes ~1 000 published articles.
 *
 * @phpstan-type PublicArticle array{kind: ArticleKind, slug: string, title: string, lede: string, text: string, subjects: Subjects, image: ?HeaderImage, publishedAt: \DateTimeImmutable}
 * @phpstan-type ArticleCard array{slug: string, title: string, lede: string, image: ?HeaderImage, publishedAt: \DateTimeImmutable}
 * @phpstan-type AdminArticleRow array{id: string, kind: ArticleKind, title: string, slug: string, status: ArticleStatus, publishedAt: ?\DateTimeImmutable}
 * @phpstan-type EditableArticle array{id: string, kind: ArticleKind, title: string, slug: string, lede: string, text: string, subjects: Subjects, image: ?HeaderImage, status: ArticleStatus, publishedAt: ?\DateTimeImmutable}
 */
final readonly class DbalArticles
{
    /** Articles per index page (`DbalPlaces`' constant, copied). */
    public const int PER_PAGE = 20;

    /** The last index page served (OFFSET ≤ 980); a larger `page` is dropped to 1 by the controller. */
    public const int MAX_PAGE = 50;

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * The article at `/{section}/{slug}`, if it exists, is of that kind **and** is published; null
     * otherwise. Served by `uniq_editorial_article_kind_slug`.
     *
     * @return PublicArticle|null
     */
    public function findPublished(ArticleKind $kind, ArticleSlug $slug): ?array
    {
        /** @var array{kind: string, slug: string, title: string, lede: string, text: string, subjects: string, header_image: ?string, published_at: string}|false $row */
        $row = $this->connection->fetchAssociative(
            "SELECT kind, slug, title, lede, text, subjects, header_image, published_at
             FROM editorial_article
             WHERE kind = :kind AND slug = :slug AND status = 'published'",
            ['kind' => $kind->value, 'slug' => $slug->toString()],
        );

        if (false === $row) {
            return null;
        }

        return [
            'kind' => ArticleKind::from($row['kind']),
            'slug' => $row['slug'],
            'title' => $row['title'],
            'lede' => $row['lede'],
            'text' => $row['text'],
            'subjects' => $this->subjects($row['subjects']),
            'image' => $this->image($row['header_image']),
            // A published row always has one (E-9).
            'publishedAt' => $this->instant($row['published_at']) ?? throw new \UnexpectedValueException('A published article has no published_at.'),
        ];
    }

    /**
     * One page of a section's published articles. News and General: newest first by the first
     * publish (E-9 — a republish never bumps an old story), ties by id. Brand and Model: A–Z by
     * title. `total` is the window count of the matching rows (one statement, ADR-0038's shape); a
     * page past the last has no row to carry it and reads 0.
     *
     * @return array{total: int, articles: list<ArticleCard>}
     */
    public function published(ArticleKind $kind, int $page): array
    {
        $order = match ($kind) {
            ArticleKind::News, ArticleKind::General => 'published_at DESC, id DESC',
            ArticleKind::Brand, ArticleKind::Model => 'lower(title), id',
        };

        /** @var list<array{slug: string, title: string, lede: string, header_image: ?string, published_at: string, total: int|string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            "SELECT slug, title, lede, header_image, published_at, COUNT(*) OVER () AS total
             FROM editorial_article
             WHERE kind = :kind AND status = 'published'
             ORDER BY {$order}
             LIMIT ".self::PER_PAGE.' OFFSET :offset',
            ['kind' => $kind->value, 'offset' => (max(1, min(self::MAX_PAGE, $page)) - 1) * self::PER_PAGE],
            ['offset' => ParameterType::INTEGER],
        );

        return [
            'total' => [] === $rows ? 0 : (int) $rows[0]['total'],
            'articles' => array_map(fn (array $row): array => [
                'slug' => $row['slug'],
                'title' => $row['title'],
                'lede' => $row['lede'],
                'image' => $this->image($row['header_image']),
                'publishedAt' => $this->instant($row['published_at']) ?? throw new \UnexpectedValueException('A published article has no published_at.'),
            ], $rows),
        ];
    }

    /**
     * Every article, newest first (UUIDv7 ids are minted in time order), optionally of one kind and
     * one status.
     *
     * ponytail: no LIMIT — one admin, hundreds of rows; page it like the public index past a few
     * thousand.
     *
     * @return list<AdminArticleRow>
     */
    public function forAdmin(?ArticleKind $kind, ?ArticleStatus $status): array
    {
        $where = ['TRUE'];
        $params = [];

        if (null !== $kind) {
            $where[] = 'kind = :kind';
            $params['kind'] = $kind->value;
        }

        if (null !== $status) {
            $where[] = 'status = :status';
            $params['status'] = $status->value;
        }

        /** @var list<array{id: string, kind: string, title: string, slug: string, status: string, published_at: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, kind, title, slug, status, published_at
             FROM editorial_article
             WHERE '.implode(' AND ', $where).'
             ORDER BY id DESC',
            $params,
        );

        return array_map(fn (array $row): array => [
            'id' => $row['id'],
            'kind' => ArticleKind::from($row['kind']),
            'title' => $row['title'],
            'slug' => $row['slug'],
            'status' => ArticleStatus::from($row['status']),
            'publishedAt' => $this->instant($row['published_at']),
        ], $rows);
    }

    /**
     * The edit page's prefill and preview: the article in any status; null for an unknown or a
     * malformed id (no statement).
     *
     * @phpstan-impure a second call may see another tab's change
     *
     * @return EditableArticle|null
     */
    public function findForAdmin(string $id): ?array
    {
        try {
            $articleId = ArticleId::fromString($id);
        } catch (InvalidArticleId) {
            return null;
        }

        /** @var array{id: string, kind: string, title: string, slug: string, lede: string, text: string, subjects: string, header_image: ?string, status: string, published_at: ?string}|false $row */
        $row = $this->connection->fetchAssociative(
            'SELECT id, kind, title, slug, lede, text, subjects, header_image, status, published_at FROM editorial_article WHERE id = :id',
            ['id' => $articleId->toString()],
        );

        if (false === $row) {
            return null;
        }

        return [
            'id' => $row['id'],
            'kind' => ArticleKind::from($row['kind']),
            'title' => $row['title'],
            'slug' => $row['slug'],
            'lede' => $row['lede'],
            'text' => $row['text'],
            'subjects' => $this->subjects($row['subjects']),
            'image' => $this->image($row['header_image']),
            'status' => ArticleStatus::from($row['status']),
            'publishedAt' => $this->instant($row['published_at']),
        ];
    }

    private function subjects(string $stored): Subjects
    {
        $subjects = $this->connection->convertToPHPValue($stored, SubjectsType::NAME);

        return $subjects instanceof Subjects ? $subjects : throw new \UnexpectedValueException('An article has no subjects value.');
    }

    private function image(?string $stored): ?HeaderImage
    {
        /** @var HeaderImage|null $image */
        $image = $this->connection->convertToPHPValue($stored, HeaderImageType::NAME);

        return $image;
    }

    private function instant(?string $stored): ?\DateTimeImmutable
    {
        /** @var \DateTimeImmutable|null $instant */
        $instant = $this->connection->convertToPHPValue($stored, Types::DATETIMETZ_IMMUTABLE);

        return $instant;
    }
}

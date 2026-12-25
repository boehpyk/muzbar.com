<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Persistence\Doctrine;

use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Domain\Editorial\ValueObject\GearBrandId;
use App\Domain\Editorial\ValueObject\GearModelId;
use App\Domain\Editorial\ValueObject\MatchKey;
use App\Domain\Editorial\ValueObject\Subjects;
use App\Infrastructure\Editorial\Http\ArticleSection;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/**
 * The gear list as the pages read it (ADR-0045): a read model with no port, through DBAL, so a page
 * still renders after a unique violation closed the EntityManager. One statement per method.
 */
final readonly class DbalGear
{
    /** Articles shown on a listing page. */
    private const int ARTICLES = 5;

    public function __construct(
        private Connection $connection,
    ) {
    }

    /**
     * Every brand A–Z with its number of models.
     *
     * ponytail: no LIMIT — one admin and about 700 brands; page it if it grows to thousands.
     *
     * @return list<array{id: string, name: string, models: int}>
     */
    public function brands(): array
    {
        /** @var list<array{id: string, name: string, models: int}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT b.id, b.name, COUNT(m.id) AS models
             FROM editorial_gear_brand b LEFT JOIN editorial_gear_model m ON m.brand_id = b.id
             GROUP BY b.id ORDER BY lower(b.name), b.id',
        );

        return $rows;
    }

    /**
     * @param string $id a UUID (the route's requirement)
     *
     * @return array{id: string, name: string}|null
     */
    public function brand(string $id): ?array
    {
        /** @var array{id: string, name: string}|false $row */
        $row = $this->connection->fetchAssociative('SELECT id, name FROM editorial_gear_brand WHERE id = :id', ['id' => $id]);

        return false === $row ? null : $row;
    }

    /** @return list<array{id: string, name: string}> A–Z */
    public function models(string $brandId): array
    {
        /** @var list<array{id: string, name: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT id, name FROM editorial_gear_model WHERE brand_id = :brand ORDER BY lower(name), id',
            ['brand' => $brandId],
        );

        return $rows;
    }

    /** @return array<string, true> the match key of every brand, as a set */
    public function brandKeys(): array
    {
        /** @var list<string> $keys */
        $keys = $this->connection->fetchFirstColumn('SELECT match_key FROM editorial_gear_brand');

        return array_fill_keys($keys, true);
    }

    /**
     * The model names of the brand called `$brandLabel` (any spelling with its key), A–Z: what the
     * listing form suggests. It takes a name, not an id, because a listing knows only Catalog's option.
     *
     * @return list<string>
     */
    public function modelNamesFor(string $brandLabel): array
    {
        $key = MatchKey::of($brandLabel);

        if (null === $key) {
            return [];
        }

        /** @var list<string> $names */
        $names = $this->connection->fetchFirstColumn(
            'SELECT m.name FROM editorial_gear_model m JOIN editorial_gear_brand b ON b.id = m.brand_id
             WHERE b.match_key = :key ORDER BY lower(m.name), m.id',
            ['key' => $key->toString()],
        );

        return $names;
    }

    /**
     * Published articles about the model called `$modelText` of the brand called `$brandLabel`, newest
     * first; **when there are none**, those about the brand itself (G-9). Both names come as a listing
     * shows them, in any spelling. No statement when the brand has no key: a Model without a Brand
     * matches nothing.
     *
     * @return list<array{section: string, slug: string, title: string}>
     */
    public function articlesAbout(string $brandLabel, ?string $modelText): array
    {
        $brand = MatchKey::of($brandLabel);

        if (null === $brand) {
            return [];
        }

        // `@>` against NULL (no such brand or model) is NULL, which matches nothing. An empty model key
        // is no row's key. Never jsonb's `?` operator: PDO reads it as a placeholder.
        /** @var list<array{kind: string, slug: string, title: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            "WITH brand AS (SELECT id FROM editorial_gear_brand WHERE match_key = :brand),
             article AS (
                SELECT id, kind, slug, title, published_at,
                    subjects->'models' @> (
                        SELECT to_jsonb(m.id::text) FROM editorial_gear_model m JOIN brand ON brand.id = m.brand_id WHERE m.match_key = :model
                    ) AS about_model,
                    subjects->'brands' @> (SELECT to_jsonb(id::text) FROM brand) AS about_brand
                FROM editorial_article
                WHERE status = 'published'
             )
             SELECT kind, slug, title FROM article
             WHERE about_model OR (about_brand AND NOT EXISTS (SELECT 1 FROM article WHERE about_model))
             ORDER BY published_at DESC, id DESC
             LIMIT ".self::ARTICLES,
            ['brand' => $brand->toString(), 'model' => MatchKey::of($modelText ?? '')?->toString() ?? ''],
        );

        return array_map(static fn (array $row): array => [
            'section' => ArticleSection::segmentOf(ArticleKind::from($row['kind'])),
            'slug' => $row['slug'],
            'title' => $row['title'],
        ], $rows);
    }

    /**
     * The current names and keys of an article's subjects, A–Z, a brand before its models; `model` is
     * null for a brand subject. Ids with no row are absent. No statement when there are no subjects.
     *
     * @return list<array{brand: string, brandKey: string, model: ?string, modelKey: ?string}>
     */
    public function subjectsOf(Subjects $subjects): array
    {
        if ($subjects->isEmpty()) {
            return [];
        }

        /** @var list<array{brand: string, brand_key: string, model: ?string, model_key: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT brand, brand_key, model, model_key FROM (
                SELECT name AS brand, match_key AS brand_key, NULL AS model, NULL AS model_key
                FROM editorial_gear_brand WHERE id IN (:brands)
                UNION ALL
                SELECT b.name, b.match_key, m.name, m.match_key
                FROM editorial_gear_model m JOIN editorial_gear_brand b ON b.id = m.brand_id WHERE m.id IN (:models)
             ) subject
             ORDER BY lower(brand), brand_key, lower(model) NULLS FIRST, model_key',
            [
                'brands' => self::orNone(array_map(static fn (GearBrandId $id): string => $id->toString(), $subjects->brands())),
                'models' => self::orNone(array_map(static fn (GearModelId $id): string => $id->toString(), $subjects->models())),
            ],
            ['brands' => ArrayParameterType::STRING, 'models' => ArrayParameterType::STRING],
        );

        return array_map(static fn (array $row): array => [
            'brand' => $row['brand'],
            'brandKey' => $row['brand_key'],
            'model' => $row['model'],
            'modelKey' => $row['model_key'],
        ], $rows);
    }

    /**
     * The ids of the brands with these match keys, and of their models with these model keys, for the
     * admin's "About" field. No brand keys: no statement.
     *
     * @param list<string> $brandKeys
     * @param list<string> $modelKeys
     *
     * @return array{brands: array<string, string>, models: array<string, array<string, string>>} ids by brand key, and by brand key then model key
     */
    public function idsByKey(array $brandKeys, array $modelKeys): array
    {
        $ids = ['brands' => [], 'models' => []];

        if ([] === $brandKeys) {
            return $ids;
        }

        /** @var list<array{brand_id: string, brand_key: string, model_id: ?string, model_key: ?string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT b.id AS brand_id, b.match_key AS brand_key, m.id AS model_id, m.match_key AS model_key
             FROM editorial_gear_brand b
             LEFT JOIN editorial_gear_model m ON m.brand_id = b.id AND m.match_key IN (:models)
             WHERE b.match_key IN (:brands)',
            ['brands' => $brandKeys, 'models' => [] === $modelKeys ? [''] : $modelKeys],
            ['brands' => ArrayParameterType::STRING, 'models' => ArrayParameterType::STRING],
        );

        foreach ($rows as $row) {
            $ids['brands'][$row['brand_key']] = $row['brand_id'];
            if (null !== $row['model_id'] && null !== $row['model_key']) {
                $ids['models'][$row['brand_key']][$row['model_key']] = $row['model_id'];
            }
        }

        return $ids;
    }

    /**
     * `IN ()` is a syntax error, so an empty list becomes a uuid no row has.
     *
     * @param list<string> $ids
     *
     * @return list<string>
     */
    private static function orNone(array $ids): array
    {
        return [] === $ids ? ['00000000-0000-0000-0000-000000000000'] : $ids;
    }
}

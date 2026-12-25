<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Persistence\Doctrine;

use App\Domain\Editorial\ValueObject\MatchKey;
use Doctrine\DBAL\Connection;

/**
 * The gear list as the pages read it (ADR-0045): a read model with no port, through DBAL, so a page
 * still renders after a unique violation closed the EntityManager. One statement per method.
 */
final readonly class DbalGear
{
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
}

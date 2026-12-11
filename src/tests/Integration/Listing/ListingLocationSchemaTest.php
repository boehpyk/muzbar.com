<?php

declare(strict_types=1);

namespace App\Tests\Integration\Listing;

use App\Tests\Factory\ListingFactory;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * listing-location AC-11: the two columns and the both-or-neither CHECK, read from the PostgreSQL
 * catalogs. DBAL does not introspect CHECKs, so `make migration.make` cannot notice a dropped one —
 * this test is its only guard (mutation (r)).
 */
final class ListingLocationSchemaTest extends KernelTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
    }

    public function testBothColumnsAreNullableDoublePrecision(): void
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT column_name, data_type, is_nullable FROM information_schema.columns
             WHERE table_schema = 'public' AND table_name = 'listing_listing' AND column_name LIKE 'location\\_%'
             ORDER BY column_name",
        );

        self::assertSame([
            ['column_name' => 'location_latitude', 'data_type' => 'double precision', 'is_nullable' => 'YES'],
            ['column_name' => 'location_longitude', 'data_type' => 'double precision', 'is_nullable' => 'YES'],
        ], $rows);
    }

    public function testTheBothOrNeitherCheckExists(): void
    {
        $definition = $this->db->fetchOne(
            "SELECT pg_get_constraintdef(oid) FROM pg_constraint
             WHERE conrelid = 'listing_listing'::regclass AND contype = 'c' AND conname = 'chk_listing_listing_location_pair'",
        );

        self::assertIsString($definition, 'The CHECK is missing.');
        self::assertStringContainsString('location_latitude IS NULL', $definition);
        self::assertStringContainsString('location_longitude IS NULL', $definition);
    }

    /** One failed statement poisons the surrounding DAMA transaction, so one column per test. */
    #[DataProvider('columns')]
    public function testARawUpdateOfOneCoordinateAloneFailsWithTheCheck(string $column): void
    {
        $id = ListingFactory::createOne()->id()->toString();

        try {
            $this->db->executeStatement(\sprintf('UPDATE listing_listing SET %s = 59.35 WHERE id = ?', $column), [$id]);
            self::fail($column.' alone was accepted.');
        } catch (DriverException $e) {
            self::assertSame('23514', $e->getSQLState());
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function columns(): iterable
    {
        yield 'latitude' => ['location_latitude'];
        yield 'longitude' => ['location_longitude'];
    }

    public function testARawUpdateOfBothCoordinatesAndOfNeitherIsAccepted(): void
    {
        $id = ListingFactory::createOne()->id()->toString();

        $this->db->executeStatement('UPDATE listing_listing SET location_latitude = 59.35, location_longitude = 18.05 WHERE id = ?', [$id]);
        $this->db->executeStatement('UPDATE listing_listing SET location_latitude = NULL, location_longitude = NULL WHERE id = ?', [$id]);

        self::assertSame([null, null], (array) $this->db->fetchNumeric('SELECT location_latitude, location_longitude FROM listing_listing WHERE id = ?', [$id]));
    }
}

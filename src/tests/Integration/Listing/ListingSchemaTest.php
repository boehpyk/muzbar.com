<?php

declare(strict_types=1);

namespace App\Tests\Integration\Listing;

use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\ListingRepository;
use App\Domain\Listing\ValueObject\ListingId;
use App\Domain\Listing\ValueObject\Photo;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\SchemaTool;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * AC-20: the migrated `listing_listing` table, read from the PostgreSQL catalogs.
 */
final class ListingSchemaTest extends KernelTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
    }

    public function testTheColumnsHaveExactlyTheSpecifiedTypesAndNullability(): void
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT column_name, data_type, character_maximum_length, is_nullable
             FROM information_schema.columns
             WHERE table_schema = 'public' AND table_name = 'listing_listing'
             ORDER BY column_name",
        );

        $actual = [];
        foreach ($rows as $row) {
            $actual[\is_string($row['column_name']) ? $row['column_name'] : '?'] = [$row['data_type'], $row['character_maximum_length'], $row['is_nullable']];
        }

        self::assertSame([
            'category_id' => ['uuid', null, 'NO'],
            'description' => ['character varying', 5000, 'NO'],
            'expires_at' => ['timestamp with time zone', null, 'YES'],
            'id' => ['uuid', null, 'NO'],
            'location_latitude' => ['double precision', null, 'YES'],
            'location_longitude' => ['double precision', null, 'YES'],
            'photos' => ['jsonb', null, 'NO'],
            'price_amount' => ['bigint', null, 'NO'],
            'price_currency' => ['character varying', 3, 'NO'],
            'published_at' => ['timestamp with time zone', null, 'YES'],
            'renewal_reminded_for' => ['timestamp with time zone', null, 'YES'],
            'seller_id' => ['uuid', null, 'NO'],
            'status' => ['character varying', 16, 'NO'],
            'taken_down_at' => ['timestamp with time zone', null, 'YES'],
            'title' => ['character varying', 120, 'NO'],
        ], $actual);
    }

    /** listing-publish AC-8. */
    public function testPublishedAtIsWholeSecondAndNullableDefaultingToNull(): void
    {
        $row = $this->db->fetchAssociative(
            "SELECT datetime_precision, column_default, is_nullable FROM information_schema.columns
             WHERE table_schema = 'public' AND table_name = 'listing_listing' AND column_name = 'published_at'",
        );

        self::assertIsArray($row);
        self::assertSame(0, $row['datetime_precision']);
        // `DEFAULT NULL` is introspected as an explicit NULL cast; either way no value is invented.
        self::assertContains($row['column_default'], [null, 'NULL::timestamp with time zone']);
        self::assertSame('YES', $row['is_nullable']);
    }

    /** listing-expiry AC-9: whole-second, nullable, defaults to nothing. */
    public function testExpiresAtIsWholeSecondAndNullableDefaultingToNull(): void
    {
        $row = $this->db->fetchAssociative(
            "SELECT data_type, datetime_precision, column_default, is_nullable FROM information_schema.columns
             WHERE table_schema = 'public' AND table_name = 'listing_listing' AND column_name = 'expires_at'",
        );

        self::assertIsArray($row);
        self::assertSame('timestamp with time zone', $row['data_type']);
        self::assertSame(0, $row['datetime_precision']);
        self::assertContains($row['column_default'], [null, 'NULL::timestamp with time zone']);
        self::assertSame('YES', $row['is_nullable']);
    }

    /** listing-expiry AC-9: no index (plan D9) and no CHECK (ADR-0007) names the column. */
    public function testNoIndexAndNoCheckConstraintNamesExpiresAt(): void
    {
        $indexes = $this->db->fetchFirstColumn(
            "SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'listing_listing' AND indexdef LIKE '%expires_at%'",
        );
        $checks = $this->db->fetchFirstColumn(
            "SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = 'listing_listing'::regclass AND contype = 'c'",
        );

        self::assertSame([], $indexes);
        self::assertSame([], array_values(array_filter($checks, static fn (mixed $def): bool => \is_string($def) && str_contains($def, 'expires_at'))));
    }

    /** listing-renewal-reminder AC-15: whole-second, nullable, defaults to nothing. */
    public function testRenewalRemindedForIsWholeSecondAndNullableDefaultingToNull(): void
    {
        $row = $this->db->fetchAssociative(
            "SELECT data_type, datetime_precision, column_default, is_nullable FROM information_schema.columns
             WHERE table_schema = 'public' AND table_name = 'listing_listing' AND column_name = 'renewal_reminded_for'",
        );

        self::assertIsArray($row);
        self::assertSame('timestamp with time zone', $row['data_type']);
        self::assertSame(0, $row['datetime_precision']);
        self::assertContains($row['column_default'], [null, 'NULL::timestamp with time zone']);
        self::assertSame('YES', $row['is_nullable']);
    }

    /** listing-renewal-reminder AC-15: no index (plan D9) and no CHECK names the column. */
    public function testNoIndexAndNoCheckConstraintNamesRenewalRemindedFor(): void
    {
        $indexes = $this->db->fetchFirstColumn(
            "SELECT indexdef FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'listing_listing' AND indexdef LIKE '%renewal_reminded_for%'",
        );
        $checks = $this->db->fetchFirstColumn(
            "SELECT pg_get_constraintdef(oid) FROM pg_constraint WHERE conrelid = 'listing_listing'::regclass AND contype = 'c'",
        );

        self::assertSame([], $indexes);
        self::assertSame([], array_values(array_filter($checks, static fn (mixed $def): bool => \is_string($def) && str_contains($def, 'renewal_reminded_for'))));
    }

    public function testARowWrittenWithoutPublishedAtReadsAsADraftThatWasNeverPublished(): void
    {
        $id = '018f5b2a-0000-7000-8000-0000000000aa';
        $this->db->executeStatement(
            "INSERT INTO listing_listing (id, seller_id, category_id, title, description, price_amount, price_currency, status)
             VALUES (?, '018f5b2a-0000-7000-8000-0000000000a1', '018f5b2a-0000-7000-8000-0000000000e1', 'Legacy', '', 100, 'EUR', 'draft')",
            [$id],
        );

        self::assertSame(['draft', null], array_values($this->db->fetchAssociative('SELECT status, published_at FROM listing_listing WHERE id = ?', [$id]) ?: []));
    }

    /** listing-photos AC-24: the default stays, so an `INSERT` that does not name the column works. */
    public function testPhotosDefaultsToAnEmptyJsonbList(): void
    {
        $id = '018f5b2a-0000-7000-8000-0000000000ab';
        $this->insertADraft($id);

        self::assertSame('[]', $this->db->fetchOne('SELECT photos::text FROM listing_listing WHERE id = ?', [$id]));
    }

    /** listing-photos AC-24: a photo-only write leaves the search text row alone. */
    public function testAPhotoOnlyWriteDoesNotTouchTheSearchText(): void
    {
        $id = '018f5b2a-0000-7000-8000-0000000000ac';
        $this->insertADraft($id);
        // `ctid` moves with every UPDATE of the row, also within one transaction.
        $version = fn (): mixed => $this->db->fetchOne('SELECT ctid::text FROM search_listing_text WHERE listing_id = ?', [$id]);
        $before = $version();
        self::assertIsString($before);
        $repository = self::getContainer()->get(ListingRepository::class);
        $categories = self::getContainer()->get(Categories::class);
        self::assertInstanceOf(ListingRepository::class, $repository);
        self::assertInstanceOf(Categories::class, $categories);

        $categories->holdSteady(static function () use ($repository, $id): void {
            $listing = $repository->getLocked(ListingId::fromString($id));
            $listing->addPhoto($listing->sellerId(), Photo::of(str_repeat('a', 32), 1, 1));
            $repository->savePhotos($listing);
        });

        self::assertNotSame('[]', $this->db->fetchOne('SELECT photos::text FROM listing_listing WHERE id = ?', [$id]));
        self::assertSame($before, $version());
        $this->db->executeStatement("UPDATE listing_listing SET title = 'Other' WHERE id = ?", [$id]);
        self::assertNotSame($before, $version(), 'The probe sees a rewrite.');
    }

    private function insertADraft(string $id): void
    {
        $this->db->executeStatement(
            "INSERT INTO listing_listing (id, seller_id, category_id, title, description, price_amount, price_currency, status)
             VALUES (?, '018f5b2a-0000-7000-8000-0000000000a1', '018f5b2a-0000-7000-8000-0000000000e1', 'Legacy', '', 100, 'EUR', 'draft')",
            [$id],
        );
    }

    public function testThePrimaryKeyIsId(): void
    {
        $columns = $this->db->fetchFirstColumn(
            "SELECT a.attname FROM pg_constraint c
             JOIN pg_attribute a ON a.attrelid = c.conrelid AND a.attnum = ANY (c.conkey)
             WHERE c.conrelid = 'listing_listing'::regclass AND c.contype = 'p'",
        );

        self::assertSame(['id'], $columns);
    }

    public function testTheOnlySecondaryIndexesAreSellerAndCategory(): void
    {
        $indexes = $this->db->fetchAllAssociative(
            "SELECT indexname, indexdef FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'listing_listing' AND indexname <> 'listing_listing_pkey' ORDER BY indexname",
        );

        self::assertCount(2, $indexes);
        self::assertSame('idx_listing_listing_category', $indexes[0]['indexname']);
        self::assertStringEndsWith('(category_id)', \is_string($indexes[0]['indexdef']) ? $indexes[0]['indexdef'] : '');
        self::assertSame('idx_listing_listing_seller', $indexes[1]['indexname']);
        self::assertStringEndsWith('(seller_id)', \is_string($indexes[1]['indexdef']) ? $indexes[1]['indexdef'] : '');
    }

    /**
     * No FK to or from another aggregate (ADR-0009 d.4). The one exception is not an aggregate:
     * `search_listing_text` is a derivation of this row, kept by a trigger, and goes with it
     * (ADR-0025, search-full-text plan D5).
     */
    public function testTheOnlyForeignKeyIsTheSearchTextIndexCascadingFromIt(): void
    {
        $keys = $this->db->fetchFirstColumn(
            "SELECT conrelid::regclass::text || ' ' || pg_get_constraintdef(oid) FROM pg_constraint
             WHERE contype = 'f' AND (conrelid = 'listing_listing'::regclass OR confrelid = 'listing_listing'::regclass)",
        );

        self::assertSame(['search_listing_text FOREIGN KEY (listing_id) REFERENCES listing_listing(id) ON DELETE CASCADE'], $keys);
    }

    public function testTheMappingAndTheTableAgreeSoAMigrationDiffWouldBeEmpty(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);

        $statements = (new SchemaTool($em))->getUpdateSchemaSql($em->getMetadataFactory()->getAllMetadata());
        $mine = array_values(array_filter($statements, static fn (string $sql): bool => str_contains($sql, 'listing_listing')));

        self::assertSame([], $mine);
    }
}

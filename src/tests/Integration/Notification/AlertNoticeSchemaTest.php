<?php

declare(strict_types=1);

namespace App\Tests\Integration\Notification;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * search-alert-match AC-24 (and the schema half of AC-19): `notification_alert_notice`, read from the
 * PostgreSQL catalogs. The table is unmapped and excluded by `schema_filter`, so neither
 * `migration.make` nor `schema:validate` can see it — this is its only shape guard. A column change
 * is a hand-written migration plus an update here.
 */
final class AlertNoticeSchemaTest extends KernelTestCase
{
    private Connection $db;

    protected function setUp(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
    }

    public function testTheColumnsAreExactlyTheThreeSpecifiedAllNotNull(): void
    {
        $rows = $this->db->fetchAllAssociative(
            "SELECT column_name, data_type, is_nullable FROM information_schema.columns
             WHERE table_schema = 'public' AND table_name = 'notification_alert_notice' ORDER BY column_name",
        );

        $actual = [];
        foreach ($rows as $row) {
            $actual[\is_string($row['column_name']) ? $row['column_name'] : '?'] = [$row['data_type'], $row['is_nullable']];
        }

        self::assertSame([
            'listing_id' => ['uuid', 'NO'],
            'noticed_at' => ['timestamp with time zone', 'NO'],
            'subscriber_id' => ['uuid', 'NO'],
        ], $actual);
    }

    public function testThePrimaryKeyIsSubscriberThenListingAndNothingElseConstrainsTheTable(): void
    {
        $constraints = $this->db->fetchAllAssociative(
            "SELECT c.contype, pg_get_constraintdef(c.oid) AS def FROM pg_constraint c
             WHERE c.conrelid = 'public.notification_alert_notice'::regclass ORDER BY c.contype",
        );

        self::assertCount(1, $constraints, 'Only the primary key: no FK (ADR-0009), no CHECK, no second unique.');
        self::assertSame('p', $constraints[0]['contype']);
        self::assertSame('PRIMARY KEY (subscriber_id, listing_id)', $constraints[0]['def']);
    }

    public function testTheOnlyIndexIsThePrimaryKeys(): void
    {
        $indexes = $this->db->fetchFirstColumn("SELECT indexname FROM pg_indexes WHERE schemaname = 'public' AND tablename = 'notification_alert_notice'");

        self::assertSame(['notification_alert_notice_pkey'], $indexes);
    }

    public function testNoColumnOfAnyNotificationTableCouldHoldAnUnsubscribeToken(): void
    {
        $columns = $this->db->fetchFirstColumn(
            "SELECT table_name || '.' || column_name FROM information_schema.columns
             WHERE table_schema = 'public' AND table_name LIKE 'notification\\_%' ORDER BY 1",
        );

        self::assertNotSame([], $columns, 'The scan found no notification columns, so it would pass vacuously.');
        self::assertSame([], array_values(array_filter($columns, static fn (mixed $c): bool => \is_string($c) && 1 === preg_match('/token|hmac|signature|secret|unsubscribe/i', $c))), 'The unsubscribe link is derived, never stored (AC-19).');
    }
}

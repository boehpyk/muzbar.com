<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * `search-alert-match` (ADR-0034 d.6): the notice ledger — N-11's claim, "this member was told about
 * this listing". Hand-written: the table is unmapped (a claim is not an aggregate, ADR-0007
 * amendment) and excluded by `doctrine.dbal.schema_filter`, so `migration.make` cannot see it —
 * `AlertNoticeSchemaTest` (AC-24) is its only shape guard; a column change is a hand-written migration
 * **plus** that test. The PK is the claim and the only index. No FK (ADR-0009). On the erasure list.
 */
final class Version20261204120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create notification_alert_notice';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE notification_alert_notice (subscriber_id UUID NOT NULL, listing_id UUID NOT NULL, noticed_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, PRIMARY KEY (subscriber_id, listing_id))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE notification_alert_notice');
    }
}

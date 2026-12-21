<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * `admin-moderation` (ADR-0042 D4): when a moderator last took a listing or a place down. No
 * backfill (nothing was ever taken down), no index, no CHECK. The `taken_down` status itself needs
 * no DDL (`varchar(16)`). Migrate before (or with) the code: both columns are mapped. Rollback drops
 * every take-down instant, and the previous code cannot hydrate a `taken_down` row (enum
 * `ValueError` → a 500 on that owner's pages): before rolling back the code, run
 * `UPDATE … SET status = 'withdrawn' WHERE status = 'taken_down'` on both tables.
 */
final class Version20261221120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add taken_down_at to listing_listing and directory_service_provider';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE listing_listing ADD taken_down_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE directory_service_provider ADD taken_down_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE listing_listing DROP taken_down_at');
        $this->addSql('ALTER TABLE directory_service_provider DROP taken_down_at');
    }
}

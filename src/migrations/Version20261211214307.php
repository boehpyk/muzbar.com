<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * `listing-location` (ADR-0039, plan D5): a listing's optional area, two nullable doubles already
 * snapped to the 0.05° grid by `Location`. The CHECK is hand-added — the mapping cannot declare it
 * and DBAL does not introspect CHECKs, so `make migration.make` never re-diffs it (verified). It keeps
 * L-35's "both or neither" true in the row even for a raw `UPDATE`. No index (plan D6), no backfill:
 * NULL/NULL is "no location". Additive: old code's INSERT omits both columns and passes the CHECK,
 * so migrate before or with the code. Rolling this back drops every stored area.
 */
final class Version20261211214307 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add listing_listing.location_latitude/location_longitude and their pair CHECK';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE listing_listing ADD location_latitude DOUBLE PRECISION DEFAULT NULL');
        $this->addSql('ALTER TABLE listing_listing ADD location_longitude DOUBLE PRECISION DEFAULT NULL');
        $this->addSql('ALTER TABLE listing_listing ADD CONSTRAINT chk_listing_listing_location_pair CHECK ((location_latitude IS NULL) = (location_longitude IS NULL))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE listing_listing DROP CONSTRAINT chk_listing_listing_location_pair');
        $this->addSql('ALTER TABLE listing_listing DROP location_latitude');
        $this->addSql('ALTER TABLE listing_listing DROP location_longitude');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * listing-photos (ADR-0047): a listing's ordered photos, `jsonb` through `ListingPhotosType`.
 *
 * The default stays (unlike `rooms`'): the previous image, which does not name the column, must still
 * insert between this migration and the deploy, and after a rollback. A constant default does not
 * rewrite the table. **Migrate before or with the code.** `down()` drops every reference to the files.
 */
final class Version20261226160000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add listing_listing.photos';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE listing_listing ADD photos JSONB DEFAULT '[]' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE listing_listing DROP photos');
    }
}

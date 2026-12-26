<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * place-photos (ADR-0047's shape, guarded by `version`): a place's ordered photos, `jsonb` through
 * `ServiceProviderPhotosType`.
 *
 * The default stays (unlike `rooms`'): the previous image, which does not name the column, must still
 * insert between this migration and the deploy, and after a rollback. A constant default does not
 * rewrite the table. **Migrate before or with the code.** `down()` drops every reference to the files.
 */
final class Version20261226170000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add directory_service_provider.photos';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE directory_service_provider ADD photos JSONB DEFAULT '[]' NOT NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE directory_service_provider DROP photos');
    }
}

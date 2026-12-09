<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * `directory-rooms-equipment` (ADR-0037 D12): a place's rooms, `jsonb` through `RoomListType`.
 * Added WITH a default so existing rows get `[]`, then the default is dropped — the mapping declares
 * none, so `make migration.make` stays empty (a declared `jsonb` default risks a re-diff). Migrate
 * before (or with) the code: every Directory read names `rooms`.
 */
final class Version20261209194420 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add directory_service_provider.rooms';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE directory_service_provider ADD rooms JSONB DEFAULT '[]' NOT NULL");
        $this->addSql('ALTER TABLE directory_service_provider ALTER rooms DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE directory_service_provider DROP rooms');
    }
}

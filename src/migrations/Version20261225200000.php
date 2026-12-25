<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * gear-reference S3 (ADR-0045): the gear an article is about, `jsonb` through `SubjectsType`. Added
 * with a default so existing rows get empty subjects, then the default is dropped (the mapping
 * declares none). **Migrate before the code**: every article page reads the column. A code rollback
 * needs `down()` too — the old code inserts no value into a NOT NULL column — which discards them.
 */
final class Version20261225200000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add editorial_article.subjects';
    }

    public function up(Schema $schema): void
    {
        $this->addSql("ALTER TABLE editorial_article ADD subjects JSONB DEFAULT '{\"brands\": [], \"models\": []}' NOT NULL");
        $this->addSql('ALTER TABLE editorial_article ALTER subjects DROP DEFAULT');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE editorial_article DROP subjects');
    }
}

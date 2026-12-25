<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * article-header-image (ADR-0046): an article's one optional picture, `jsonb` through
 * `HeaderImageType`; null = none. **Migrate before or with the code**: the sections and
 * `/admin/articles` read the column. The previous code runs after it.
 */
final class Version20261225220657 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add editorial_article.header_image';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE editorial_article ADD header_image JSONB DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE editorial_article DROP header_image');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * `editorial-articles` (ADR-0041): the Editorial context's one table. `uniq_editorial_article_kind_slug`
 * is E-6's guarantee and the article page's lookup; no other index (decision 7), no FK, no backfill.
 * Migrate before (or with) the code: `/admin/articles…` and the four sections read this table.
 */
final class Version20261220193949 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create editorial_article';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE editorial_article (kind VARCHAR(16) NOT NULL, title VARCHAR(150) NOT NULL, slug VARCHAR(100) NOT NULL, lede VARCHAR(300) NOT NULL, text TEXT NOT NULL, status VARCHAR(16) NOT NULL, published_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_editorial_article_kind_slug ON editorial_article (kind, slug)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE editorial_article');
    }
}

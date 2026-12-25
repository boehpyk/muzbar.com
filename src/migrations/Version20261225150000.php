<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * gear-reference S1 (ADR-0045): the curated brand and model list. The unique indexes are G-3's and
 * G-4's guarantee, and the second also serves "models of a brand". Migrate before the code: the
 * listing form and `/admin/gear` read both tables.
 */
final class Version20261225150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create editorial_gear_brand and editorial_gear_model';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE editorial_gear_brand (match_key VARCHAR(100) NOT NULL, id UUID NOT NULL, name VARCHAR(100) NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_editorial_gear_brand_match_key ON editorial_gear_brand (match_key)');
        $this->addSql('CREATE TABLE editorial_gear_model (match_key VARCHAR(100) NOT NULL, id UUID NOT NULL, brand_id UUID NOT NULL, name VARCHAR(100) NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_editorial_gear_model_brand_match_key ON editorial_gear_model (brand_id, match_key)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE editorial_gear_model');
        $this->addSql('DROP TABLE editorial_gear_brand');
    }
}

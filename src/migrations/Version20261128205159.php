<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * `seller-contact-handles` (ADR-0029): the `SellerProfile` table. The primary key is the seller's id
 * (L-20); no FK (ADR-0009), no CHECK (L-18 is the aggregate's), no index beyond the key.
 */
final class Version20261128205159 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create listing_seller_profile';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE listing_seller_profile (phone VARCHAR(16) DEFAULT NULL, phone_shown BOOLEAN NOT NULL, telegram VARCHAR(32) DEFAULT NULL, telegram_shown BOOLEAN NOT NULL, seller_id UUID NOT NULL, PRIMARY KEY (seller_id))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE listing_seller_profile');
    }
}

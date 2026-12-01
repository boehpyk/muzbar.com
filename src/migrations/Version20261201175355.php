<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * `seller-contact-relay` (ADR-0030): the `Enquiry` table. Ids and timestamps only — no text column,
 * ever (plan D2). No FK (ADR-0009), no index beyond the key (every read is by primary key).
 */
final class Version20261201175355 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create listing_enquiry';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE listing_enquiry (listing_id UUID NOT NULL, seller_id UUID NOT NULL, buyer_id UUID NOT NULL, sent_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, answered_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, reported_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE listing_enquiry');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * `listing-renewal-reminder` (ADR-0032): `listing_listing.renewal_reminded_for` (L-33, plan D2) —
 * the `expires_at` the last renewal reminder warned about. Written only by the claim
 * (`DoctrineListingRepository::saveRenewalReminder()`, plan D5).
 *
 * **No backfill**: every live listing is unreminded for its current period, which is true. No index
 * (plan D9), no CHECK.
 */
final class Version20261202224018 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add listing_listing.renewal_reminded_for (the expiry the last renewal reminder warned about)';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE listing_listing ADD renewal_reminded_for TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE listing_listing DROP renewal_reminded_for');
    }
}

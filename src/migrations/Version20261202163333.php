<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * `listing-expiry` (ADR-0031): `listing_listing.expires_at` (L-29), no index (D9), no CHECK (D2).
 *
 * The backfill (plan D10, hand-added):
 *  - migration time + 30 d, never `published_at + 30 d`, which would hide every listing older than
 *    30 days on deploy;
 *  - withdrawn rows too, so "null exactly when never published" holds in the data, not only in new
 *    rows (the status hides them; publish-again overwrites the value);
 *  - `WHERE expires_at IS NULL` makes it idempotent, so it can be re-run by hand after a rollback
 *    (docs/infrastructure.md §Listing: `expires_at` backfill);
 *  - it does not fire `trg_search_listing_text` (that trigger is `UPDATE OF title, description`);
 *  - `now()` is the one deliberate database clock (D4): deploy time is what the backfill means.
 */
final class Version20261202163333 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add listing_listing.expires_at and backfill published/withdrawn rows to now + 30 days';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE listing_listing ADD expires_at TIMESTAMP(0) WITH TIME ZONE DEFAULT NULL');
        $this->addSql("UPDATE listing_listing SET expires_at = date_trunc('second', now()) + interval '30 days' WHERE published_at IS NOT NULL AND expires_at IS NULL");
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE listing_listing DROP expires_at');
    }
}

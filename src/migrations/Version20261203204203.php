<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * `search-alert-subscribe` (ADR-0033): the Notification context's first table. The unique index is
 * N-4's backstop (`save()` is `ON CONFLICT … DO NOTHING`) and the only index: every other read leads
 * with `subscriber_id`, cancel is by primary key. No FK (ADR-0009), no email, no token, no paused
 * column (N-8: paused is derived). On the erasure list.
 */
final class Version20261203204203 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Create notification_search_alert';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE notification_search_alert (subscriber_id UUID NOT NULL, criteria JSONB NOT NULL, criteria_key VARCHAR(64) NOT NULL, created_at TIMESTAMP(0) WITH TIME ZONE NOT NULL, id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX uniq_notification_search_alert_subscriber_criteria ON notification_search_alert (subscriber_id, criteria_key)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE notification_search_alert');
    }
}

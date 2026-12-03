<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Sondages : date limite, relances (F-96, F-97), suivi d'un sondage d'une autre instance (F-99). */
final class Version20261128150000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sondages : date limite, relances, autres instances';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE poll_subscription (id UUID NOT NULL, snapshot JSON NOT NULL, holds JSON NOT NULL, gone BOOLEAN NOT NULL, fetched_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, origin VARCHAR(300) NOT NULL, token_hash VARCHAR(64) NOT NULL, token_encrypted TEXT NOT NULL, hold_calendar_id UUID DEFAULT NULL, owner_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE UNIQUE INDEX poll_subscription_once ON poll_subscription (owner_id, token_hash)');
        $this->addSql('CREATE INDEX IDX_4DFA6788F715A776 ON poll_subscription (hold_calendar_id)');
        $this->addSql('CREATE INDEX IDX_4DFA67887E3C61F9 ON poll_subscription (owner_id)');
        $this->addSql('ALTER TABLE poll_subscription ADD CONSTRAINT FK_4DFA6788F715A776 FOREIGN KEY (hold_calendar_id) REFERENCES calendar_account (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE poll_subscription ADD CONSTRAINT FK_4DFA67887E3C61F9 FOREIGN KEY (owner_id) REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE poll ADD deadline TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('ALTER TABLE poll_invitee ADD reminder_count INT DEFAULT 0 NOT NULL');
        $this->addSql('ALTER TABLE poll_invitee ADD reminded_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE poll_subscription');
        $this->addSql('ALTER TABLE poll DROP deadline');
        $this->addSql('ALTER TABLE poll_invitee DROP reminder_count');
        $this->addSql('ALTER TABLE poll_invitee DROP reminded_at');
    }
}

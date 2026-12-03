<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/** Sondages et prises de rendez-vous (F-90 à F-95), et événements provisoires. */
final class Version20261128100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Sondages de dates et créneaux provisoires';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE TABLE poll_invitee (id UUID NOT NULL, message_id VARCHAR(400) DEFAULT NULL, sent_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, responded_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL, answers JSON NOT NULL, comment VARCHAR(500) NOT NULL, email VARCHAR(180) NOT NULL, name VARCHAR(160) NOT NULL, token_hash VARCHAR(64) NOT NULL, token_encrypted TEXT NOT NULL, user_id UUID DEFAULT NULL, hold_calendar_id UUID DEFAULT NULL, poll_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE TABLE poll_hold (id UUID NOT NULL, uid VARCHAR(255) NOT NULL, title VARCHAR(300) NOT NULL, confirmed BOOLEAN NOT NULL, slot_id UUID NOT NULL, user_id UUID NOT NULL, calendar_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE TABLE poll (id UUID NOT NULL, title VARCHAR(200) NOT NULL, description TEXT NOT NULL, location VARCHAR(300) NOT NULL, message TEXT NOT NULL, mode VARCHAR(10) NOT NULL, status VARCHAR(10) NOT NULL, visibility VARCHAR(10) NOT NULL, chosen_slot_id UUID DEFAULT NULL, created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, calendar_id UUID DEFAULT NULL, mail_account_id UUID DEFAULT NULL, owner_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE TABLE poll_slot (id UUID NOT NULL, starts_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, ends_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL, booked_by_id UUID DEFAULT NULL, poll_id UUID NOT NULL, PRIMARY KEY (id))');
        $this->addSql('CREATE INDEX IDX_BFF5202537A1329 ON poll_invitee (message_id)');
        $this->addSql('CREATE UNIQUE INDEX poll_invitee_token ON poll_invitee (token_hash)');
        $this->addSql('CREATE UNIQUE INDEX poll_invitee_email ON poll_invitee (poll_id, email)');
        $this->addSql('CREATE INDEX IDX_BFF5202A76ED395 ON poll_invitee (user_id)');
        $this->addSql('CREATE INDEX IDX_BFF5202F715A776 ON poll_invitee (hold_calendar_id)');
        $this->addSql('CREATE INDEX IDX_BFF52023C947C0F ON poll_invitee (poll_id)');
        $this->addSql('CREATE UNIQUE INDEX poll_hold_once ON poll_hold (slot_id, user_id)');
        $this->addSql('CREATE INDEX IDX_A88C06DD59E5119C ON poll_hold (slot_id)');
        $this->addSql('CREATE INDEX IDX_A88C06DDA76ED395 ON poll_hold (user_id)');
        $this->addSql('CREATE INDEX IDX_A88C06DDA40A2C8 ON poll_hold (calendar_id)');
        $this->addSql('CREATE INDEX IDX_84BCFA457E3C61F98B8E8428 ON poll (owner_id, created_at)');
        $this->addSql('CREATE INDEX IDX_84BCFA45A40A2C8 ON poll (calendar_id)');
        $this->addSql('CREATE INDEX IDX_84BCFA454FA8B546 ON poll (mail_account_id)');
        $this->addSql('CREATE INDEX IDX_84BCFA457E3C61F9 ON poll (owner_id)');
        $this->addSql('CREATE INDEX IDX_1B482BBDF4A5BD90 ON poll_slot (booked_by_id)');
        $this->addSql('CREATE INDEX IDX_1B482BBD3C947C0F ON poll_slot (poll_id)');
        $this->addSql('ALTER TABLE poll_invitee ADD CONSTRAINT FK_BFF5202A76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE poll_invitee ADD CONSTRAINT FK_BFF5202F715A776 FOREIGN KEY (hold_calendar_id) REFERENCES calendar_account (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE poll_invitee ADD CONSTRAINT FK_BFF52023C947C0F FOREIGN KEY (poll_id) REFERENCES poll (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE poll_hold ADD CONSTRAINT FK_A88C06DD59E5119C FOREIGN KEY (slot_id) REFERENCES poll_slot (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE poll_hold ADD CONSTRAINT FK_A88C06DDA76ED395 FOREIGN KEY (user_id) REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE poll_hold ADD CONSTRAINT FK_A88C06DDA40A2C8 FOREIGN KEY (calendar_id) REFERENCES calendar_account (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE poll ADD CONSTRAINT FK_84BCFA45A40A2C8 FOREIGN KEY (calendar_id) REFERENCES calendar_account (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE poll ADD CONSTRAINT FK_84BCFA454FA8B546 FOREIGN KEY (mail_account_id) REFERENCES mail_account (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE poll ADD CONSTRAINT FK_84BCFA457E3C61F9 FOREIGN KEY (owner_id) REFERENCES app_user (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE poll_slot ADD CONSTRAINT FK_1B482BBDF4A5BD90 FOREIGN KEY (booked_by_id) REFERENCES poll_invitee (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE poll_slot ADD CONSTRAINT FK_1B482BBD3C947C0F FOREIGN KEY (poll_id) REFERENCES poll (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE calendar_event ADD provisional BOOLEAN DEFAULT false NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE poll_slot DROP CONSTRAINT FK_1B482BBDF4A5BD90');
        $this->addSql('DROP TABLE poll_hold');
        $this->addSql('DROP TABLE poll_slot');
        $this->addSql('DROP TABLE poll_invitee');
        $this->addSql('DROP TABLE poll');
        $this->addSql('ALTER TABLE calendar_event DROP provisional');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261216120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add lease column and partial indexes to outbox_messages';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE outbox_messages ADD claimed_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('DROP INDEX IDX_OUTBOX_PENDING');
        $this->addSql('CREATE INDEX IDX_OUTBOX_PENDING ON outbox_messages (available_at, created_at, id) WHERE processed_at IS NULL');
        $this->addSql('CREATE INDEX IDX_OUTBOX_PROCESSED ON outbox_messages (processed_at) WHERE processed_at IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_OUTBOX_PROCESSED');
        $this->addSql('DROP INDEX IDX_OUTBOX_PENDING');
        $this->addSql('CREATE INDEX IDX_OUTBOX_PENDING ON outbox_messages (processed_at, available_at)');
        $this->addSql('ALTER TABLE outbox_messages DROP COLUMN claimed_until');
    }
}

<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261215090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add outbox_messages table';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE outbox_messages (
              id UUID NOT NULL,
              kind VARCHAR(50) NOT NULL,
              payload TEXT NOT NULL,
              created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              available_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              processed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
              attempts INT NOT NULL,
              last_error TEXT DEFAULT NULL,
              PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE INDEX IDX_OUTBOX_PENDING ON outbox_messages (processed_at, available_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE outbox_messages');
    }
}

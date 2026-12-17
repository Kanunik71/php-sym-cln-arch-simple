<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261217090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add users.deleted_at for soft delete';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE users ADD deleted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');
        $this->addSql('CREATE INDEX IDX_USERS_DELETED_AT ON users (deleted_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_USERS_DELETED_AT');
        $this->addSql('ALTER TABLE users DROP deleted_at');
    }
}

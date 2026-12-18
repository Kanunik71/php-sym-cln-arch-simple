<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261218100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add index on refresh_tokens.revoked_at for cleanup';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX IDX_REFRESH_TOKEN_REVOKED_AT ON refresh_tokens (revoked_at)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_REFRESH_TOKEN_REVOKED_AT');
    }
}

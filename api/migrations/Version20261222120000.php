<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261222120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add composite owner/id index for keyset asset cleanup batches';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX IDX_ASSETS_OWNER_ID_ID ON assets (owner_id, id)');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_ASSETS_OWNER_ID_ID');
    }
}

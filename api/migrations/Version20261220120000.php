<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add indexes for file owner batches and expired temporary cleanup';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('CREATE INDEX IDX_FILES_OWNER_ID_ID ON files (owner_id, id)');
        $this->addSql('CREATE INDEX IDX_FILES_TMP_CLEANUP ON files (updated_at, id) WHERE status = \'Temporary\'');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP INDEX IDX_FILES_TMP_CLEANUP');
        $this->addSql('DROP INDEX IDX_FILES_OWNER_ID_ID');
    }
}

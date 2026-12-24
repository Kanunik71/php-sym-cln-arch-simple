<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261223090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop checksum_sha256 from file_uploads';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE file_uploads DROP checksum_sha256');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE file_uploads ADD checksum_sha256 VARCHAR(64) DEFAULT NULL');
    }
}

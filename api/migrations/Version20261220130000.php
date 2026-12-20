<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261220130000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Add file_uploads table for presigned upload sessions';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE file_uploads (
              id UUID NOT NULL,
              owner_id UUID NOT NULL,
              original_name VARCHAR(255) NOT NULL,
              mime_type VARCHAR(127) NOT NULL,
              size_bytes INT NOT NULL,
              checksum_sha256 VARCHAR(64) DEFAULT NULL,
              staging_key VARCHAR(512) NOT NULL,
              status VARCHAR(20) NOT NULL,
              expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              PRIMARY KEY(id)
            )
            SQL);
        $this->addSql('CREATE INDEX IDX_FILE_UPLOADS_OWNER ON file_uploads (owner_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_FILE_UPLOADS_STAGING_KEY ON file_uploads (staging_key)');
        $this->addSql('CREATE INDEX IDX_FILE_UPLOADS_EXPIRES ON file_uploads (expires_at, id) WHERE status IN (\'Pending\', \'Failed\')');
        $this->addSql('CREATE INDEX IDX_FILE_UPLOADS_UPDATED ON file_uploads (updated_at, id) WHERE status IN (\'Confirming\', \'Completed\')');
        $this->addSql('ALTER TABLE file_uploads ADD CONSTRAINT FK_FILE_UPLOADS_OWNER FOREIGN KEY (owner_id) REFERENCES users (id) NOT DEFERRABLE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE file_uploads DROP CONSTRAINT FK_FILE_UPLOADS_OWNER');
        $this->addSql('DROP INDEX IDX_FILE_UPLOADS_UPDATED');
        $this->addSql('DROP INDEX IDX_FILE_UPLOADS_EXPIRES');
        $this->addSql('DROP INDEX UNIQ_FILE_UPLOADS_STAGING_KEY');
        $this->addSql('DROP INDEX IDX_FILE_UPLOADS_OWNER');
        $this->addSql('DROP TABLE file_uploads');
    }
}

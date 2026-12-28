<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261227090000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Initial schema with accounts, account scoping and soft delete retention';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE accounts (
              id UUID NOT NULL,
              name VARCHAR(255) NOT NULL,
              owner_id UUID NOT NULL,
              created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              deleted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
              PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE INDEX IDX_ACCOUNTS_OWNER_ID ON accounts (owner_id)');
        $this->addSql('CREATE INDEX IDX_ACCOUNTS_DELETED_AT ON accounts (deleted_at) WHERE deleted_at IS NOT NULL');

        $this->addSql(<<<'SQL'
            CREATE TABLE account_users (
              id UUID NOT NULL,
              account_id UUID NOT NULL,
              user_id UUID NOT NULL,
              role VARCHAR(16) NOT NULL,
              created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE UNIQUE INDEX UNIQ_ACCOUNT_USER ON account_users (account_id, user_id)');
        $this->addSql('CREATE INDEX IDX_ACCOUNT_USERS_USER_ID ON account_users (user_id)');
        $this->addSql('CREATE INDEX IDX_ACCOUNT_USERS_ACCOUNT_ID ON account_users (account_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE users (
              id UUID NOT NULL,
              fname VARCHAR(100) DEFAULT NULL,
              lname VARCHAR(100) DEFAULT NULL,
              email VARCHAR(255) NOT NULL,
              password VARCHAR(255) NOT NULL,
              city VARCHAR(100) DEFAULT NULL,
              phone VARCHAR(20) DEFAULT NULL,
              created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              avatar_file_id UUID DEFAULT NULL,
              last_account_id UUID DEFAULT NULL,
              deleted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
              PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE UNIQUE INDEX UNIQ_1483A5E9E7927C74 ON users (email)');
        $this->addSql('CREATE INDEX IDX_1483A5E945A576B2 ON users (avatar_file_id)');
        $this->addSql('CREATE INDEX IDX_USERS_DELETED_AT ON users (deleted_at)');
        $this->addSql('CREATE INDEX IDX_USERS_LAST_ACCOUNT_ID ON users (last_account_id) WHERE last_account_id IS NOT NULL');

        $this->addSql(<<<'SQL'
            CREATE TABLE refresh_tokens (
              id UUID NOT NULL,
              user_id UUID NOT NULL,
              account_id UUID DEFAULT NULL,
              token_hash VARCHAR(64) NOT NULL,
              family_id UUID NOT NULL,
              created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              revoked_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
              PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE INDEX IDX_REFRESH_TOKEN_USER ON refresh_tokens (user_id)');
        $this->addSql('CREATE INDEX IDX_REFRESH_TOKEN_ACCOUNT ON refresh_tokens (account_id)');
        $this->addSql('CREATE INDEX IDX_REFRESH_TOKEN_FAMILY ON refresh_tokens (family_id)');
        $this->addSql('CREATE INDEX IDX_REFRESH_TOKEN_EXPIRES ON refresh_tokens (expires_at)');
        $this->addSql('CREATE INDEX IDX_REFRESH_TOKEN_REVOKED_AT ON refresh_tokens (revoked_at)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_REFRESH_TOKEN_HASH ON refresh_tokens (token_hash)');

        $this->addSql(<<<'SQL'
            CREATE TABLE assets (
              id UUID NOT NULL,
              account_id UUID NOT NULL,
              name VARCHAR(255) NOT NULL,
              price NUMERIC(10, 2) NOT NULL,
              type VARCHAR(255) NOT NULL,
              owner_id UUID NOT NULL,
              created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              deleted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
              PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE INDEX IDX_79D17D8E7E3C61F9 ON assets (owner_id)');
        $this->addSql('CREATE INDEX IDX_ASSETS_OWNER_ID_ID ON assets (owner_id, id)');
        $this->addSql('CREATE INDEX IDX_ASSETS_ACCOUNT_ID_ID ON assets (account_id, id)');
        $this->addSql('CREATE INDEX IDX_ASSETS_DELETED_AT ON assets (deleted_at) WHERE deleted_at IS NOT NULL');

        $this->addSql(<<<'SQL'
            CREATE TABLE asset_file (
              position INT NOT NULL,
              asset_id UUID NOT NULL,
              file_id UUID NOT NULL,
              PRIMARY KEY (asset_id, file_id)
            )
        SQL);
        $this->addSql('CREATE INDEX IDX_68FBF3D85DA1941 ON asset_file (asset_id)');
        $this->addSql('CREATE INDEX IDX_68FBF3D893CB796C ON asset_file (file_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE tasks (
              id UUID NOT NULL,
              account_id UUID NOT NULL,
              owner_id UUID NOT NULL,
              name VARCHAR(255) NOT NULL,
              parent_id UUID DEFAULT NULL,
              estimate_time INT DEFAULT NULL,
              status VARCHAR(255) NOT NULL,
              created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              cancel_reason VARCHAR(1000) DEFAULT NULL,
              finished_date TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
              cancellation_date TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
              deleted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
              PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE INDEX IDX_505865977E3C61F9 ON tasks (owner_id)');
        $this->addSql('CREATE INDEX IDX_50586597727ACA70 ON tasks (parent_id)');
        $this->addSql('CREATE INDEX IDX_TASK_ACCOUNT_ID_ID ON tasks (account_id, id)');
        $this->addSql('CREATE INDEX IDX_TASKS_DELETED_AT ON tasks (deleted_at) WHERE deleted_at IS NOT NULL');

        $this->addSql(<<<'SQL'
            CREATE TABLE asset_task (
              asset_id UUID NOT NULL,
              task_id UUID NOT NULL,
              PRIMARY KEY (asset_id, task_id)
            )
        SQL);
        $this->addSql('CREATE INDEX IDX_B61A1EED5DA1941 ON asset_task (asset_id)');
        $this->addSql('CREATE INDEX IDX_B61A1EED8DB60186 ON asset_task (task_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE task_groups (
              id UUID NOT NULL,
              account_id UUID NOT NULL,
              owner_id UUID NOT NULL,
              name VARCHAR(255) NOT NULL,
              status VARCHAR(255) NOT NULL,
              created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              deleted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
              PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE INDEX IDX_CBC4BDA37E3C61F9 ON task_groups (owner_id)');
        $this->addSql('CREATE INDEX IDX_TASK_GROUP_ACCOUNT_ID_ID ON task_groups (account_id, id)');
        $this->addSql('CREATE INDEX IDX_TASK_GROUPS_DELETED_AT ON task_groups (deleted_at) WHERE deleted_at IS NOT NULL');

        $this->addSql(<<<'SQL'
            CREATE TABLE task_group_task (
              task_group_id UUID NOT NULL,
              task_id UUID NOT NULL,
              PRIMARY KEY (task_group_id, task_id)
            )
        SQL);
        $this->addSql('CREATE INDEX IDX_6737CBFABE94330B ON task_group_task (task_group_id)');
        $this->addSql('CREATE INDEX IDX_6737CBFA8DB60186 ON task_group_task (task_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE task_users (
              id UUID NOT NULL,
              user_id UUID NOT NULL,
              status VARCHAR(255) NOT NULL,
              task_id UUID NOT NULL,
              PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE UNIQUE INDEX UNIQ_TASK_USER ON task_users (task_id, user_id)');
        $this->addSql('CREATE INDEX IDX_D327BEC98DB60186 ON task_users (task_id)');
        $this->addSql('CREATE INDEX IDX_D327BEC9A76ED395 ON task_users (user_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE files (
              id UUID NOT NULL,
              account_id UUID DEFAULT NULL,
              owner_id UUID NOT NULL,
              original_name VARCHAR(255) NOT NULL,
              mime_type VARCHAR(127) NOT NULL,
              size_bytes INT NOT NULL,
              storage_key VARCHAR(512) NOT NULL,
              status VARCHAR(255) NOT NULL,
              created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              deleted_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
              PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE INDEX IDX_63540597E3C61F9 ON files (owner_id)');
        $this->addSql('CREATE INDEX IDX_FILES_OWNER_ID_ID ON files (owner_id, id)');
        $this->addSql('CREATE INDEX IDX_FILES_ACCOUNT_ID_ID ON files (account_id, id)');
        $this->addSql('CREATE INDEX IDX_FILES_TMP_CLEANUP ON files (updated_at, id) WHERE status = \'Temporary\'');
        $this->addSql('CREATE INDEX IDX_FILES_DELETED_AT ON files (deleted_at) WHERE deleted_at IS NOT NULL');

        $this->addSql(<<<'SQL'
            CREATE TABLE file_uploads (
              id UUID NOT NULL,
              account_id UUID NOT NULL,
              owner_id UUID NOT NULL,
              original_name VARCHAR(255) NOT NULL,
              mime_type VARCHAR(127) NOT NULL,
              size_bytes INT NOT NULL,
              staging_key VARCHAR(512) NOT NULL,
              status VARCHAR(20) NOT NULL,
              expires_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE INDEX IDX_FILE_UPLOADS_OWNER ON file_uploads (owner_id)');
        $this->addSql('CREATE INDEX IDX_FILE_UPLOADS_ACCOUNT_ID ON file_uploads (account_id)');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_FILE_UPLOADS_STAGING_KEY ON file_uploads (staging_key)');
        $this->addSql('CREATE INDEX IDX_FILE_UPLOADS_EXPIRES ON file_uploads (expires_at, id) WHERE status IN (\'Pending\', \'Failed\')');
        $this->addSql('CREATE INDEX IDX_FILE_UPLOADS_UPDATED ON file_uploads (updated_at, id) WHERE status IN (\'Confirming\', \'Completed\')');

        $this->addSql(<<<'SQL'
            CREATE TABLE user_notification_preferences (
              id UUID NOT NULL,
              user_id UUID NOT NULL,
              account_id UUID NOT NULL,
              preferences JSONB NOT NULL,
              created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE UNIQUE INDEX UNIQ_USER_NOTIFICATION_PREFERENCES_USER_ACCOUNT ON user_notification_preferences (user_id, account_id)');
        $this->addSql('CREATE INDEX IDX_USER_NOTIFICATION_PREFERENCES_ACCOUNT ON user_notification_preferences (account_id, id)');
        $this->addSql('CREATE INDEX IDX_207F257FA76ED395 ON user_notification_preferences (user_id)');

        $this->addSql(<<<'SQL'
            CREATE TABLE outbox_messages (
              id UUID NOT NULL,
              type VARCHAR(100) NOT NULL,
              payload TEXT NOT NULL,
              created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              available_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              processed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
              claimed_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
              claim_token UUID DEFAULT NULL,
              failed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
              attempts INT NOT NULL,
              last_error TEXT DEFAULT NULL,
              PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE INDEX IDX_OUTBOX_PENDING ON outbox_messages (available_at, created_at, id) WHERE processed_at IS NULL AND failed_at IS NULL');
        $this->addSql('CREATE INDEX IDX_OUTBOX_PROCESSED ON outbox_messages (processed_at) WHERE processed_at IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_OUTBOX_FAILED ON outbox_messages (failed_at) WHERE failed_at IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('DROP TABLE outbox_messages');
        $this->addSql('DROP TABLE user_notification_preferences');
        $this->addSql('DROP TABLE file_uploads');
        $this->addSql('DROP TABLE files');
        $this->addSql('DROP TABLE task_users');
        $this->addSql('DROP TABLE task_group_task');
        $this->addSql('DROP TABLE task_groups');
        $this->addSql('DROP TABLE asset_task');
        $this->addSql('DROP TABLE tasks');
        $this->addSql('DROP TABLE asset_file');
        $this->addSql('DROP TABLE assets');
        $this->addSql('DROP TABLE refresh_tokens');
        $this->addSql('DROP TABLE users');
        $this->addSql('DROP TABLE account_users');
        $this->addSql('DROP TABLE accounts');
    }
}

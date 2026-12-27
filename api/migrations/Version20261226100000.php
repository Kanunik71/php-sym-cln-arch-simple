<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261226100000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Drop all foreign key constraints: referential integrity is maintained by the application';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE asset_file DROP CONSTRAINT FK_68FBF3D85DA1941');
        $this->addSql('ALTER TABLE asset_file DROP CONSTRAINT FK_68FBF3D893CB796C');
        $this->addSql('ALTER TABLE assets DROP CONSTRAINT FK_79D17D8E7E3C61F9');
        $this->addSql('ALTER TABLE asset_task DROP CONSTRAINT FK_B61A1EED5DA1941');
        $this->addSql('ALTER TABLE asset_task DROP CONSTRAINT FK_B61A1EED8DB60186');
        $this->addSql('ALTER TABLE files DROP CONSTRAINT FK_63540597E3C61F9');
        $this->addSql('ALTER TABLE refresh_tokens DROP CONSTRAINT FK_9BACE7E1A76ED395');
        $this->addSql('ALTER TABLE task_groups DROP CONSTRAINT FK_CBC4BDA37E3C61F9');
        $this->addSql('ALTER TABLE task_group_task DROP CONSTRAINT FK_6737CBFABE94330B');
        $this->addSql('ALTER TABLE task_group_task DROP CONSTRAINT FK_6737CBFA8DB60186');
        $this->addSql('ALTER TABLE task_users DROP CONSTRAINT FK_D327BEC98DB60186');
        $this->addSql('ALTER TABLE task_users DROP CONSTRAINT FK_D327BEC9A76ED395');
        $this->addSql('ALTER TABLE tasks DROP CONSTRAINT FK_505865977E3C61F9');
        $this->addSql('ALTER TABLE tasks DROP CONSTRAINT FK_50586597727ACA70');
        $this->addSql('ALTER TABLE user_notification_preferences DROP CONSTRAINT FK_USER_NOTIFICATION_PREFERENCES_USER_ID');
        $this->addSql('ALTER TABLE users DROP CONSTRAINT FK_1483A5E945A576B2');
        $this->addSql('ALTER TABLE file_uploads DROP CONSTRAINT FK_FILE_UPLOADS_OWNER');
    }

    public function down(Schema $schema): void
    {
        // Restoring constraints fails if orphan rows already exist: expected for a
        // schema without foreign keys, the down path is intended for a clean database.
        $this->addSql('ALTER TABLE asset_file ADD CONSTRAINT FK_68FBF3D85DA1941 FOREIGN KEY (asset_id) REFERENCES assets (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE asset_file ADD CONSTRAINT FK_68FBF3D893CB796C FOREIGN KEY (file_id) REFERENCES files (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE assets ADD CONSTRAINT FK_79D17D8E7E3C61F9 FOREIGN KEY (owner_id) REFERENCES users (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE asset_task ADD CONSTRAINT FK_B61A1EED5DA1941 FOREIGN KEY (asset_id) REFERENCES assets (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE asset_task ADD CONSTRAINT FK_B61A1EED8DB60186 FOREIGN KEY (task_id) REFERENCES tasks (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE files ADD CONSTRAINT FK_63540597E3C61F9 FOREIGN KEY (owner_id) REFERENCES users (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE refresh_tokens ADD CONSTRAINT FK_9BACE7E1A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE task_groups ADD CONSTRAINT FK_CBC4BDA37E3C61F9 FOREIGN KEY (owner_id) REFERENCES users (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE task_group_task ADD CONSTRAINT FK_6737CBFABE94330B FOREIGN KEY (task_group_id) REFERENCES task_groups (id) ON DELETE CASCADE NOT DEFERRABLE');
        $this->addSql('ALTER TABLE task_group_task ADD CONSTRAINT FK_6737CBFA8DB60186 FOREIGN KEY (task_id) REFERENCES tasks (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE task_users ADD CONSTRAINT FK_D327BEC98DB60186 FOREIGN KEY (task_id) REFERENCES tasks (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE task_users ADD CONSTRAINT FK_D327BEC9A76ED395 FOREIGN KEY (user_id) REFERENCES users (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE tasks ADD CONSTRAINT FK_505865977E3C61F9 FOREIGN KEY (owner_id) REFERENCES users (id) NOT DEFERRABLE');
        $this->addSql('ALTER TABLE tasks ADD CONSTRAINT FK_50586597727ACA70 FOREIGN KEY (parent_id) REFERENCES tasks (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE user_notification_preferences ADD CONSTRAINT FK_USER_NOTIFICATION_PREFERENCES_USER_ID FOREIGN KEY (user_id) REFERENCES users (id) NOT DEFERRABLE INITIALLY IMMEDIATE');
        $this->addSql('ALTER TABLE users ADD CONSTRAINT FK_1483A5E945A576B2 FOREIGN KEY (avatar_file_id) REFERENCES files (id) ON DELETE SET NULL NOT DEFERRABLE');
        $this->addSql('ALTER TABLE file_uploads ADD CONSTRAINT FK_FILE_UPLOADS_OWNER FOREIGN KEY (owner_id) REFERENCES users (id) NOT DEFERRABLE');
    }
}

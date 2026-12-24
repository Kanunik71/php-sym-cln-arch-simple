<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224120000 extends AbstractMigration
{
    public function getDescription(): string
    {
        return 'Store user notification preferences as a single JSONB snapshot per user';
    }

    public function up(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE user_notification_preferences_new (
              id UUID NOT NULL,
              user_id UUID NOT NULL,
              preferences JSONB NOT NULL,
              created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              updated_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
              PRIMARY KEY (id)
            )
        SQL);
        $this->addSql('CREATE UNIQUE INDEX UNIQ_USER_NOTIFICATION_PREFERENCES_USER_ID ON user_notification_preferences_new (user_id)');
        $this->addSql(<<<'SQL'
            INSERT INTO user_notification_preferences_new (id, user_id, preferences, created_at, updated_at)
            SELECT
              COALESCE(o.id, gen_random_uuid()),
              u.id,
              '{"user_updated": {"enabled": true, "channels": ["email", "sms"]}}'::jsonb || COALESCE(o.overrides, '{}'::jsonb),
              NOW(),
              NOW()
            FROM users u
            LEFT JOIN (
              SELECT
                p.user_id,
                (MIN(p.id::text))::uuid AS id,
                jsonb_object_agg(
                  p.type,
                  jsonb_build_object(
                    'enabled', p.enabled,
                    'channels', to_jsonb(array_remove(ARRAY[
                      CASE WHEN p.email_enabled THEN 'email' END,
                      CASE WHEN p.sms_enabled THEN 'sms' END
                    ], NULL))
                  )
                ) AS overrides
              FROM user_notification_preferences p
              WHERE p.type = 'user_updated'
              GROUP BY p.user_id
            ) o ON o.user_id = u.id
        SQL);
        $this->addSql('DROP TABLE user_notification_preferences');
        $this->addSql('ALTER TABLE user_notification_preferences_new RENAME TO user_notification_preferences');
        $this->addSql('ALTER TABLE user_notification_preferences ADD CONSTRAINT FK_USER_NOTIFICATION_PREFERENCES_USER_ID FOREIGN KEY (user_id) REFERENCES users (id) NOT DEFERRABLE INITIALLY IMMEDIATE');
    }

    public function down(Schema $schema): void
    {
        $this->addSql(<<<'SQL'
            CREATE TABLE user_notification_preferences_old (
              id UUID NOT NULL,
              user_id UUID NOT NULL,
              type VARCHAR(50) NOT NULL,
              enabled BOOLEAN NOT NULL,
              email_enabled BOOLEAN NOT NULL,
              sms_enabled BOOLEAN NOT NULL,
              PRIMARY KEY (id)
            )
        SQL);
        $this->addSql(<<<'SQL'
            INSERT INTO user_notification_preferences_old (id, user_id, type, enabled, email_enabled, sms_enabled)
            SELECT
              gen_random_uuid(),
              p.user_id,
              e.key,
              COALESCE((e.value->>'enabled')::boolean, true),
              COALESCE(e.value->'channels' @> '["email"]'::jsonb, false),
              COALESCE(e.value->'channels' @> '["sms"]'::jsonb, false)
            FROM user_notification_preferences p
            CROSS JOIN LATERAL jsonb_each(p.preferences) AS e(key, value)
            WHERE char_length(e.key) <= 50
        SQL);
        $this->addSql('DROP TABLE user_notification_preferences');
        $this->addSql('ALTER TABLE user_notification_preferences_old RENAME TO user_notification_preferences');
        $this->addSql('CREATE UNIQUE INDEX UNIQ_USER_NOTIFICATION_TYPE ON user_notification_preferences (user_id, type)');
        $this->addSql('CREATE INDEX IDX_207F257FA76ED395 ON user_notification_preferences (user_id)');
        $this->addSql('ALTER TABLE user_notification_preferences ADD CONSTRAINT FK_207F257FA76ED395 FOREIGN KEY (user_id) REFERENCES users (id) NOT DEFERRABLE INITIALLY IMMEDIATE');
    }
}

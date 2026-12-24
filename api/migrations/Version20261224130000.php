<?php

declare(strict_types=1);

namespace DoctrineMigrations;

use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

final class Version20261224130000 extends AbstractMigration
{
    private const KNOWN_CLASSES = <<<'SQL'
        'App\Application\Event\Task\TaskCreatedEvent',
        'App\Application\Event\File\FileDetachedEvent',
        'App\Application\Event\File\FileReleasedEvent',
        'App\Application\Event\TaskGroup\TaskGroupRecalculationByTaskRequestedEvent',
        'App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent',
        'App\Application\Event\User\UserRegisteredEvent',
        'App\Application\Event\User\UserUpdatedEvent'
        SQL;

    public function getDescription(): string
    {
        return 'Make outbox_messages generic: type/payload contract, claim_token, failed_at, terminal index';
    }

    public function up(Schema $schema): void
    {
        $this->addSql('ALTER TABLE outbox_messages ADD claim_token UUID DEFAULT NULL');
        $this->addSql('ALTER TABLE outbox_messages ADD failed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL');

        $this->addSql(str_replace('{%known_classes%}', self::KNOWN_CLASSES, <<<SQL
            WITH parsed AS (
                SELECT id, CASE WHEN payload IS JSON OBJECT THEN payload::jsonb END AS doc
                FROM outbox_messages
                WHERE kind = 'dispatch_message'
            )
            UPDATE outbox_messages m
            SET kind = CASE p.doc ->> 'class'
                    WHEN 'App\\Application\\Event\\Task\\TaskCreatedEvent' THEN 'task.created'
                    WHEN 'App\\Application\\Event\\File\\FileDetachedEvent' THEN 'file.detached'
                    WHEN 'App\\Application\\Event\\File\\FileReleasedEvent' THEN 'file.detached'
                    WHEN 'App\\Application\\Event\\TaskGroup\\TaskGroupRecalculationByTaskRequestedEvent' THEN 'task_group.recalculation_by_task_requested'
                    WHEN 'App\\Application\\Event\\TaskGroup\\TaskGroupRecalculationByGroupIdsRequestedEvent' THEN 'task_group.recalculation_by_group_ids_requested'
                    WHEN 'App\\Application\\Event\\User\\UserRegisteredEvent' THEN 'user.registered'
                    WHEN 'App\\Application\\Event\\User\\UserUpdatedEvent' THEN 'user.updated'
                END,
                payload = (p.doc -> 'data')::text
            FROM parsed p
            WHERE m.id = p.id
              AND jsonb_typeof(p.doc) = 'object'
              AND jsonb_typeof(p.doc -> 'data') = 'object'
              AND (p.doc ->> 'class') IN ({%known_classes%})
            SQL));
        $this->addSql(str_replace('{%known_classes%}', self::KNOWN_CLASSES, <<<SQL
            WITH parsed AS (
                SELECT id, CASE WHEN payload IS JSON OBJECT THEN payload::jsonb END AS doc
                FROM outbox_messages
                WHERE kind = 'dispatch_message'
            )
            UPDATE outbox_messages m
            SET kind = 'legacy.malformed',
                failed_at = NOW(),
                last_error = 'Legacy outbox payload is malformed'
            FROM parsed p
            WHERE m.id = p.id
              AND (
                  p.doc IS NULL
                  OR jsonb_typeof(p.doc) IS DISTINCT FROM 'object'
                  OR jsonb_typeof(p.doc -> 'data') IS DISTINCT FROM 'object'
                  OR (p.doc ->> 'class') IS NULL
                  OR (p.doc ->> 'class') NOT IN ({%known_classes%})
              )
            SQL));
        $this->addSql("UPDATE outbox_messages SET kind = 'storage.purge' WHERE kind = 'storage_purge'");

        $this->addSql('ALTER TABLE outbox_messages RENAME COLUMN kind TO type');
        $this->addSql('ALTER TABLE outbox_messages ALTER COLUMN type TYPE VARCHAR(100)');

        $this->addSql('DROP INDEX IDX_OUTBOX_PENDING');
        $this->addSql('DROP INDEX IDX_OUTBOX_PROCESSED');
        $this->addSql('CREATE INDEX IDX_OUTBOX_PENDING ON outbox_messages (available_at, created_at, id) WHERE processed_at IS NULL AND failed_at IS NULL');
        $this->addSql('CREATE INDEX IDX_OUTBOX_PROCESSED ON outbox_messages (processed_at) WHERE processed_at IS NOT NULL');
        $this->addSql('CREATE INDEX IDX_OUTBOX_FAILED ON outbox_messages (failed_at) WHERE failed_at IS NOT NULL');
    }

    public function down(Schema $schema): void
    {
        $this->addSql('ALTER TABLE outbox_messages RENAME COLUMN type TO kind');

        $this->addSql(<<<SQL
            UPDATE outbox_messages
            SET kind = 'dispatch_message',
                payload = jsonb_build_object(
                    'class',
                    CASE kind
                        WHEN 'task.created' THEN 'App\\Application\\Event\\Task\\TaskCreatedEvent'
                        WHEN 'file.detached' THEN 'App\\Application\\Event\\File\\FileDetachedEvent'
                        WHEN 'task_group.recalculation_by_task_requested' THEN 'App\\Application\\Event\\TaskGroup\\TaskGroupRecalculationByTaskRequestedEvent'
                        WHEN 'task_group.recalculation_by_group_ids_requested' THEN 'App\\Application\\Event\\TaskGroup\\TaskGroupRecalculationByGroupIdsRequestedEvent'
                        WHEN 'user.registered' THEN 'App\\Application\\Event\\User\\UserRegisteredEvent'
                        WHEN 'user.updated' THEN 'App\\Application\\Event\\User\\UserUpdatedEvent'
                    END,
                    'data',
                    payload::jsonb
                )::text
            WHERE kind IN (
                'task.created',
                'file.detached',
                'task_group.recalculation_by_task_requested',
                'task_group.recalculation_by_group_ids_requested',
                'user.registered',
                'user.updated'
            )
              AND payload IS JSON OBJECT
            SQL);
        $this->addSql("UPDATE outbox_messages SET kind = 'storage_purge' WHERE kind = 'storage.purge'");
        $this->addSql("UPDATE outbox_messages SET kind = 'dispatch_message' WHERE kind NOT IN ('dispatch_message', 'storage_purge')");

        $this->addSql('DROP INDEX IDX_OUTBOX_PENDING');
        $this->addSql('DROP INDEX IDX_OUTBOX_PROCESSED');
        $this->addSql('DROP INDEX IDX_OUTBOX_FAILED');

        $this->addSql('ALTER TABLE outbox_messages ALTER COLUMN kind TYPE VARCHAR(50)');
        $this->addSql('CREATE INDEX IDX_OUTBOX_PENDING ON outbox_messages (available_at, created_at, id) WHERE processed_at IS NULL');
        $this->addSql('CREATE INDEX IDX_OUTBOX_PROCESSED ON outbox_messages (processed_at) WHERE processed_at IS NOT NULL');

        $this->addSql('ALTER TABLE outbox_messages DROP COLUMN failed_at');
        $this->addSql('ALTER TABLE outbox_messages DROP COLUMN claim_token');
    }
}

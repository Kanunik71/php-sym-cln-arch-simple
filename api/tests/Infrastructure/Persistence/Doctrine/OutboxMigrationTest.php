<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Tests\DatabaseTestCase;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
use Doctrine\ORM\EntityManagerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Uid\Uuid;

final class OutboxMigrationTest extends DatabaseTestCase
{
    private const LEGACY_ROWS = [
        'task' => [
            'kind' => 'dispatch_message',
            'payload' => '{"class":"App\\\\Application\\\\Event\\\\Task\\\\TaskCreatedEvent","data":{"taskId":"task-1","name":"Task","estimateTime":30,"parentId":null}}',
            'expectedType' => 'task.created',
            'expectedPayload' => ['taskId' => 'task-1', 'name' => 'Task', 'estimateTime' => 30, 'parentId' => null],
        ],
        'file' => [
            'kind' => 'dispatch_message',
            'payload' => '{"class":"App\\\\Application\\\\Event\\\\File\\\\FileDetachedEvent","data":{"fileId":"file-1"}}',
            'expectedType' => 'file.detached',
            'expectedPayload' => ['fileId' => 'file-1'],
        ],
        'legacy-file' => [
            'kind' => 'dispatch_message',
            'payload' => '{"class":"App\\\\Application\\\\Event\\\\File\\\\FileReleasedEvent","data":{"fileId":"file-2"}}',
            'expectedType' => 'file.detached',
            'expectedPayload' => ['fileId' => 'file-2'],
        ],
        'recalc-task' => [
            'kind' => 'dispatch_message',
            'payload' => '{"class":"App\\\\Application\\\\Event\\\\TaskGroup\\\\TaskGroupRecalculationByTaskRequestedEvent","data":{"taskId":"task-2"}}',
            'expectedType' => 'task_group.recalculation_by_task_requested',
            'expectedPayload' => ['taskId' => 'task-2'],
        ],
        'recalc-groups' => [
            'kind' => 'dispatch_message',
            'payload' => '{"class":"App\\\\Application\\\\Event\\\\TaskGroup\\\\TaskGroupRecalculationByGroupIdsRequestedEvent","data":{"taskGroupIds":["group-1","group-2"]}}',
            'expectedType' => 'task_group.recalculation_by_group_ids_requested',
            'expectedPayload' => ['taskGroupIds' => ['group-1', 'group-2']],
        ],
        'registered' => [
            'kind' => 'dispatch_message',
            'payload' => '{"class":"App\\\\Application\\\\Event\\\\User\\\\UserRegisteredEvent","data":{"userId":"user-1"}}',
            'expectedType' => 'user.registered',
            'expectedPayload' => ['userId' => 'user-1'],
        ],
        'updated' => [
            'kind' => 'dispatch_message',
            'payload' => '{"class":"App\\\\Application\\\\Event\\\\User\\\\UserUpdatedEvent","data":{"userId":"user-2"}}',
            'expectedType' => 'user.updated',
            'expectedPayload' => ['userId' => 'user-2'],
        ],
        'storage' => [
            'kind' => 'storage_purge',
            'payload' => '{"storageKey":"files/123"}',
            'expectedType' => 'storage.purge',
            'expectedPayload' => ['storageKey' => 'files/123'],
        ],
        'broken-json' => [
            'kind' => 'dispatch_message',
            'payload' => '{broken',
            'expectedType' => 'legacy.malformed',
            'expectedPayload' => null,
        ],
        'missing-data' => [
            'kind' => 'dispatch_message',
            'payload' => '{"class":"App\\\\Application\\\\Event\\\\User\\\\UserUpdatedEvent"}',
            'expectedType' => 'legacy.malformed',
            'expectedPayload' => null,
        ],
        'unknown-class' => [
            'kind' => 'dispatch_message',
            'payload' => '{"class":"App\\\\Application\\\\Event\\\\UnknownEvent","data":{}}',
            'expectedType' => 'legacy.malformed',
            'expectedPayload' => null,
        ],
    ];

    public function testUpConvertsLegacyRowsAndBuildsNewSchemaThenDownRestores(): void
    {
        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $this->createLegacySchema($connection, self::LEGACY_ROWS);

        $this->runMigration($connection, 'up');

        $columns = $this->columns($connection);
        self::assertArrayHasKey('type', $columns);
        self::assertArrayNotHasKey('kind', $columns);
        self::assertArrayHasKey('claim_token', $columns);
        self::assertArrayHasKey('failed_at', $columns);
        self::assertSame('character varying', $columns['type']['data_type']);
        self::assertSame(100, (int) $columns['type']['character_maximum_length']);
        self::assertSame('timestamp without time zone', $columns['failed_at']['data_type']);

        $indexes = $this->indexDefinitions($connection);
        self::assertArrayHasKey('idx_outbox_pending', $indexes);
        self::assertStringContainsString('failed_at IS NULL', $indexes['idx_outbox_pending']);
        self::assertArrayHasKey('idx_outbox_processed', $indexes);
        self::assertArrayHasKey('idx_outbox_failed', $indexes);
        self::assertStringContainsString('failed_at IS NOT NULL', $indexes['idx_outbox_failed']);

        foreach (self::LEGACY_ROWS as $name => $legacy) {
            $row = $this->rowByName($connection, $name);
            self::assertSame($legacy['expectedType'], $row['type'], 'Unexpected type for '.$name);
            if ($legacy['expectedPayload'] === null) {
                self::assertSame($legacy['payload'], $row['payload'], 'Malformed payload must be preserved for '.$name);
                self::assertNotNull($row['failed_at']);
                self::assertSame('Legacy outbox payload is malformed', $row['last_error']);
            } else {
                self::assertNull($row['failed_at']);
                self::assertNull($row['last_error']);
                self::assertEquals($legacy['expectedPayload'], json_decode(self::stringColumn($row, 'payload'), true, 512, JSON_THROW_ON_ERROR));
            }
        }

        $this->runMigration($connection, 'down');

        $columns = $this->columns($connection);
        self::assertArrayHasKey('kind', $columns);
        self::assertArrayNotHasKey('type', $columns);
        self::assertArrayNotHasKey('claim_token', $columns);
        self::assertArrayNotHasKey('failed_at', $columns);
        self::assertSame('character varying', $columns['kind']['data_type']);
        self::assertSame(50, (int) $columns['kind']['character_maximum_length']);

        $indexes = $this->indexDefinitions($connection);
        self::assertArrayHasKey('idx_outbox_pending', $indexes);
        self::assertArrayHasKey('idx_outbox_processed', $indexes);
        self::assertArrayNotHasKey('idx_outbox_failed', $indexes);

        foreach (self::LEGACY_ROWS as $name => $legacy) {
            $row = $this->rowByName($connection, $name);
            if ($name === 'storage') {
                self::assertSame('storage_purge', $row['kind']);
                self::assertSame(['storageKey' => 'files/123'], json_decode(self::stringColumn($row, 'payload'), true, 512, JSON_THROW_ON_ERROR));
                continue;
            }

            self::assertSame('dispatch_message', $row['kind'], 'Unexpected kind for '.$name);
            if ($legacy['expectedPayload'] === null) {
                self::assertSame($legacy['payload'], $row['payload']);
                continue;
            }

            $payload = json_decode(self::stringColumn($row, 'payload'), true, 512, JSON_THROW_ON_ERROR);
            self::assertIsArray($payload);
            self::assertIsString($payload['class'] ?? null);
            self::assertStringStartsWith('App\\Application\\Event\\', $payload['class']);
            self::assertEquals($legacy['expectedPayload'], $payload['data']);
        }
    }

    /** @var array<string, string> */
    private array $rowIds = [];

    /**
     * @param array<string, array{kind: string, payload: string}> $rows
     */
    private function createLegacySchema(Connection $connection, array $rows): void
    {
        $this->rowIds = [];
        $connection->executeStatement('DROP TABLE outbox_messages');
        $connection->executeStatement(<<<'SQL'
            CREATE TABLE outbox_messages (
                id UUID NOT NULL,
                kind VARCHAR(50) NOT NULL,
                payload TEXT NOT NULL,
                created_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                available_at TIMESTAMP(0) WITHOUT TIME ZONE NOT NULL,
                processed_at TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                claimed_until TIMESTAMP(0) WITHOUT TIME ZONE DEFAULT NULL,
                attempts INT NOT NULL,
                last_error TEXT DEFAULT NULL,
                PRIMARY KEY (id)
            )
            SQL);
        $connection->executeStatement('CREATE INDEX IDX_OUTBOX_PENDING ON outbox_messages (available_at, created_at, id) WHERE processed_at IS NULL');
        $connection->executeStatement('CREATE INDEX IDX_OUTBOX_PROCESSED ON outbox_messages (processed_at) WHERE processed_at IS NOT NULL');

        foreach ($rows as $name => $row) {
            $id = Uuid::v7()->toRfc4122();
            $this->rowIds[$name] = $id;
            $connection->executeStatement(
                'INSERT INTO outbox_messages (id, kind, payload, created_at, available_at, attempts) VALUES (CAST(:id AS uuid), :kind, :payload, NOW(), NOW(), 0)',
                [
                    'id' => $id,
                    'kind' => $row['kind'],
                    'payload' => $row['payload'],
                ],
            );
        }
    }

    private function runMigration(Connection $connection, string $direction): void
    {
        $class = $this->migrationClass();
        if (!class_exists($class)) {
            require_once dirname(__DIR__, 4).'/migrations/Version20261224130000.php';
        }

        /** @var AbstractMigration $migration */
        $migration = new $class($connection, new NullLogger());
        $schema = new Schema();

        if ($direction === 'up') {
            $migration->up($schema);
        } else {
            $migration->down($schema);
        }

        foreach ($migration->getSql() as $query) {
            $connection->executeStatement($query->getStatement());
        }
    }

    private function migrationClass(): string
    {
        return 'DoctrineMigrations\\Version20261224130000';
    }

    /**
     * @return array<string, array{data_type: string, character_maximum_length: int|string|null}>
     */
    private function columns(Connection $connection): array
    {
        $rows = $connection->fetchAllAssociative(
            "SELECT column_name, data_type, character_maximum_length FROM information_schema.columns WHERE table_name = 'outbox_messages'",
        );
        $columns = [];
        foreach ($rows as $row) {
            $name = $row['column_name'] ?? null;
            $dataType = $row['data_type'] ?? null;
            if (!is_string($name) || !is_string($dataType)) {
                continue;
            }
            $length = $row['character_maximum_length'] ?? null;
            $columns[$name] = [
                'data_type' => $dataType,
                'character_maximum_length' => is_int($length) || is_string($length) ? $length : null,
            ];
        }

        return $columns;
    }

    /**
     * @return array<string, string>
     */
    private function indexDefinitions(Connection $connection): array
    {
        $rows = $connection->fetchAllAssociative(
            "SELECT indexname, indexdef FROM pg_indexes WHERE tablename = 'outbox_messages'",
        );
        $indexes = [];
        foreach ($rows as $row) {
            $name = $row['indexname'] ?? null;
            $definition = $row['indexdef'] ?? null;
            if (is_string($name) && is_string($definition)) {
                $indexes[strtolower($name)] = $definition;
            }
        }

        return $indexes;
    }

    /**
     * @return array<string, mixed>
     */
    private function rowByName(Connection $connection, string $name): array
    {
        $row = $connection->fetchAssociative(
            'SELECT * FROM outbox_messages WHERE id = CAST(:id AS uuid)',
            ['id' => $this->rowIds[$name] ?? ''],
        );
        self::assertIsArray($row);

        return $row;
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function stringColumn(array $row, string $column): string
    {
        $value = $row[$column] ?? null;

        if (!is_string($value)) {
            self::fail(sprintf('Column "%s" must be a string.', $column));
        }

        return $value;
    }
}

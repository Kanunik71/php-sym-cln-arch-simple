<?php

declare(strict_types=1);

namespace App\Tests\Presentation\Console\Retention;

use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\StoragePurgeService;
use App\Application\UseCase\Retention\Action\DeletedCleanupUseCase;
use App\Infrastructure\Persistence\Doctrine\Entity\FileEntity;
use App\Presentation\Console\Retention\CleanupDeletedConsole;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\DatabaseRawSqlTrait;
use DateTimeImmutable;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Component\Console\Tester\CommandTester;

final class CleanupDeletedConsoleTest extends DatabaseTestCase
{
    use DatabaseRawSqlTrait;

    public function testOutputsPurgedCountAndLogsSummaryOnlyWhenWorkDone(): void
    {
        $this->insertExpiredFile();

        $handler = new TestHandler();
        $command = new CleanupDeletedConsole(
            $this->createUseCase(),
            new Logger('command', [$handler]),
        );
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Purged 1 record(s).', $tester->getDisplay());

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Info, $records[0]->level);
        self::assertSame('app:data:cleanup-deleted', $records[0]->context['command']);
        self::assertSame(1, $records[0]->context['purged']);

        $handler->clear();
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Purged 0 record(s).', $tester->getDisplay());
        self::assertSame([], $handler->getRecords());
    }

    private function createUseCase(): DeletedCleanupUseCase
    {
        return new DeletedCleanupUseCase(
            retentionRepository: $this->bed->retentionRepository(),
            storagePurgeService: $this->bed->get(StoragePurgeService::class),
            transactionManager: $this->bed->get(TransactionManagerInterface::class),
            retentionDays: 30,
            batchSize: 100,
            batchJitterMs: 0,
        );
    }

    private function insertExpiredFile(): string
    {
        $id = UidUtils::generateString();
        $this->rawExec(
            strtr(
                'INSERT INTO {table} ({id}, {owner_id}, {original_name}, {mime_type}, {size_bytes}, {storage_key}, {status}, {created_at}, {updated_at}, {deleted_at}) VALUES (CAST(:id AS uuid), CAST(:ownerId AS uuid), :name, :mime, 1, :storageKey, :status, :createdAt, :updatedAt, :deletedAt)',
                [
                    '{table}' => FileEntity::TABLE,
                    '{id}' => FileEntity::COLUMN_ID,
                    '{owner_id}' => FileEntity::COLUMN_OWNER_ID,
                    '{original_name}' => 'original_name',
                    '{mime_type}' => 'mime_type',
                    '{size_bytes}' => 'size_bytes',
                    '{storage_key}' => FileEntity::COLUMN_STORAGE_KEY,
                    '{status}' => FileEntity::COLUMN_STATUS,
                    '{created_at}' => FileEntity::COLUMN_CREATED_AT,
                    '{updated_at}' => FileEntity::COLUMN_UPDATED_AT,
                    '{deleted_at}' => FileEntity::COLUMN_DELETED_AT,
                ],
            ),
            [
                'id' => $id,
                'ownerId' => UidUtils::generateString(),
                'name' => 'old.jpg',
                'mime' => 'image/jpeg',
                'storageKey' => 'files/'.$id,
                'status' => 'Permanent',
                'createdAt' => (new DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s'),
                'updatedAt' => (new DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s'),
                'deletedAt' => (new DateTimeImmutable('-40 days'))->format('Y-m-d H:i:s'),
            ],
        );

        return $id;
    }
}

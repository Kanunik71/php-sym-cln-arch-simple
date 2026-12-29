<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Asset\Action;

use App\Application\Event\File\FileDetachedEvent;
use App\Application\UseCase\Asset\Action\AssetCleanupOrphansUseCase;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\AssertMessengerTrait;
use App\Tests\Support\Trait\Common\DatabaseRawSqlTrait;

final class AssetCleanupOrphansUseCaseTest extends DatabaseTestCase
{
    use AssertMessengerTrait;
    use DatabaseRawSqlTrait;

    public function testRemovesOrphanAssetLinksAndQueuesFileDetachment(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $task = $this->bed->createTask($accountId, $owner->getId(), 'Existing task');
        $file = $this->bed->uploadTmpImage($accountId, $owner->getId());
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $owner->getId(),
            name: 'Asset',
            taskIds: [$task->getId()],
            imageFileIds: [$file->id],
        );
        $missingId = UidUtils::generateString();

        $this->rawExec(
            'INSERT INTO asset_task (asset_id, task_id) VALUES (CAST(:assetId AS uuid), CAST(:taskId AS uuid))',
            ['assetId' => $missingId, 'taskId' => $task->getId()],
        );
        $this->rawExec(
            'INSERT INTO asset_task (asset_id, task_id) VALUES (CAST(:assetId AS uuid), CAST(:taskId AS uuid))',
            ['assetId' => $asset->id, 'taskId' => $missingId],
        );
        $this->rawExec(
            'INSERT INTO asset_file (asset_id, file_id, position) VALUES (CAST(:assetId AS uuid), CAST(:fileId AS uuid), 1)',
            ['assetId' => $missingId, 'fileId' => $file->id],
        );

        $this->bed->clear();

        $useCase = $this->bed->get(AssetCleanupOrphansUseCase::class);
        self::assertSame(3, $useCase->execute());
        $this->bed->clear();

        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM asset_task WHERE asset_id = CAST(:id AS uuid) OR task_id = CAST(:id AS uuid)',
            ['id' => $missingId],
        ));
        self::assertSame(1, $this->rawCount(
            'SELECT COUNT(*) FROM asset_task WHERE asset_id = CAST(:assetId AS uuid) AND task_id = CAST(:taskId AS uuid)',
            ['assetId' => $asset->id, 'taskId' => $task->getId()],
        ));
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM asset_file WHERE asset_id = CAST(:id AS uuid) OR file_id = CAST(:id AS uuid)',
            ['id' => $missingId],
        ));
        self::assertSame(1, $this->rawCount(
            'SELECT COUNT(*) FROM asset_file WHERE asset_id = CAST(:assetId AS uuid) AND file_id = CAST(:fileId AS uuid)',
            ['assetId' => $asset->id, 'fileId' => $file->id],
        ));

        $this->bed->relayOutbox();
        $this->assertDispatched(
            FileDetachedEvent::class,
            predicate: static fn (FileDetachedEvent $event): bool => $event->fileId === $file->id,
        );

        self::assertSame(0, $useCase->execute());
    }

    public function testRemovesAssetFileLinkWithMissingFile(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $asset = $this->bed->createAsset(accountId: $accountId, ownerId: $owner->getId(), name: 'Asset');
        $missingFileId = UidUtils::generateString();

        $this->rawExec(
            'INSERT INTO asset_file (asset_id, file_id, position) VALUES (CAST(:assetId AS uuid), CAST(:fileId AS uuid), 0)',
            ['assetId' => $asset->id, 'fileId' => $missingFileId],
        );
        $this->bed->clear();

        $useCase = $this->bed->get(AssetCleanupOrphansUseCase::class);
        self::assertSame(1, $useCase->execute());
        $this->bed->clear();

        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM asset_file WHERE asset_id = CAST(:assetId AS uuid) AND file_id = CAST(:fileId AS uuid)',
            ['assetId' => $asset->id, 'fileId' => $missingFileId],
        ));

        $this->bed->relayOutbox();
        $this->assertDispatched(
            FileDetachedEvent::class,
            predicate: static fn (FileDetachedEvent $event): bool => $event->fileId === $missingFileId,
        );

        self::assertSame(0, $useCase->execute());
    }
}

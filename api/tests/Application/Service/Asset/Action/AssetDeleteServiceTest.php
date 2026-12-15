<?php

declare(strict_types=1);

namespace App\Tests\Application\Service\Asset\Action;

use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Service\Asset\Action\AssetDeleteService;
use App\Tests\DatabaseTestCase;

final class AssetDeleteServiceTest extends DatabaseTestCase
{
    public function testDeletesAsset(): void
    {
        $user = $this->bed->seedDefaultUser();
        $task = $this->bed->createTask(ownerId: $user->getId(), name: 'Build feature');
        $asset = $this->bed->createAssetForTask($task->getId(), $user->getId(), 'Laptop', 999.99);
        $assetId = $asset->id;

        $deleteAsset = $this->bed->get(AssetDeleteService::class);

        $deleteAsset->execute(
            userId: $user->getId(),
            assetId: $assetId,
        );

        $this->bed->clear();
        $this->assertNull($this->bed->findAssetById($assetId));
    }

    public function testPurgesImageStorageAfterTheDatabaseCommit(): void
    {
        $user = $this->bed->seedDefaultUser();
        $task = $this->bed->createTask(ownerId: $user->getId(), name: 'Build feature');
        $file = $this->bed->uploadTmpImage($user->getId());
        $asset = $this->bed->createAsset(
            ownerId: $user->getId(),
            taskIds: [$task->getId()],
            imageFileIds: [$file->id],
        );

        $storage = $this->bed->get(FileStorageInterface::class);
        $storageKey = FileModel::storageKey($file->id);
        self::assertTrue($storage->exists($storageKey));

        $this->bed->get(AssetDeleteService::class)->execute(
            userId: $user->getId(),
            assetId: $asset->id,
        );

        $this->bed->clear();
        $this->assertNull($this->bed->findAssetById($asset->id));
        self::assertTrue($storage->exists($storageKey), 'Purge is a durable intent, delivered by the relay.');

        $this->bed->relayOutbox();
        self::assertFalse($storage->exists($storageKey));
    }
}

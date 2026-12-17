<?php

declare(strict_types=1);

namespace App\Tests\Application\Service\Asset\Action;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Service\Asset\Action\AssetCreateService;
use App\Application\Service\Asset\Action\AssetDeleteService;
use App\Application\Service\File\Lifecycle\FileReleaseService;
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

        $this->bed->get(FileReleaseService::class)->execute($file->id);
        $this->bed->relayOutbox();
        self::assertFalse($storage->exists($storageKey));
        self::assertNull($this->bed->findFileById($file->id));
    }

    public function testKeepsSharedImageUntilLastAssetDeleted(): void
    {
        $user = $this->bed->seedDefaultUser();
        $file = $this->bed->uploadTmpImage($user->getId());
        $createAsset = $this->bed->get(AssetCreateService::class);
        $first = $createAsset->execute(
            new AssetCreateModel(
                name: 'Laptop',
                price: 100.0,
                type: AssetTypeEnum::Physical,
                imageFileIds: [$file->id],
            ),
            userId: $user->getId(),
        );
        $second = $createAsset->execute(
            new AssetCreateModel(
                name: 'Phone',
                price: 50.0,
                type: AssetTypeEnum::Physical,
                imageFileIds: [$file->id],
            ),
            userId: $user->getId(),
        );

        $deleteAsset = $this->bed->get(AssetDeleteService::class);
        $deleteAsset->execute(userId: $user->getId(), assetId: $first->id);
        $this->bed->get(FileReleaseService::class)->execute($file->id);

        $this->bed->clear();
        self::assertNotNull($this->bed->findFileById($file->id));
        self::assertSame([$file->id], $this->bed->assetRepository()->listFileIds($second->id));

        $deleteAsset->execute(userId: $user->getId(), assetId: $second->id);
        $this->bed->get(FileReleaseService::class)->execute($file->id);

        $this->bed->clear();
        self::assertNull($this->bed->findFileById($file->id));
    }
}

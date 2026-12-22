<?php

declare(strict_types=1);

namespace App\Tests\Application\Service\Asset\Lifecycle;

use App\Application\Port\Asset\AssetLockInterface;
use App\Application\Service\Asset\Lifecycle\AssetLifecycleService;
use App\Tests\DatabaseTestCase;
use LogicException;

final class AssetLifecycleServiceTest extends DatabaseTestCase
{
    public function testDeletesLockedAsset(): void
    {
        $user = $this->bed->seedDefaultUser();
        $task = $this->bed->createTask(ownerId: $user->getId(), name: 'Build feature');
        $file = $this->bed->uploadTmpImage($user->getId());
        $asset = $this->bed->createAsset(
            ownerId: $user->getId(),
            name: 'Laptop',
            taskIds: [$task->getId()],
            imageFileIds: [$file->id],
        );
        $assetId = $asset->id;

        $lifecycle = $this->bed->get(AssetLifecycleService::class);
        $assetLock = $this->bed->get(AssetLockInterface::class);

        $this->bed->run(function () use ($assetLock, $lifecycle, $assetId): void {
            $locked = $assetLock->lockForUpdateByIds([$assetId])[$assetId]
                ?? throw new LogicException('Seeded asset is missing.');

            $lifecycle->deleteBatch([$locked->id]);
        });
        $this->bed->relayOutbox();

        $this->bed->clear();
        $this->assertNull($this->bed->findAssetById($assetId));
        $this->assertSame([], $this->bed->assetImageLink()->listImageFileIds($assetId));
    }
}

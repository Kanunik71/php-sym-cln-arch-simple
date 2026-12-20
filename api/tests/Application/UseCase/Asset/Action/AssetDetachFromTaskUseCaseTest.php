<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Asset\Action;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Exception\Asset\UnauthorizedAssetAccessException;
use App\Application\UseCase\Asset\Action\AssetDetachFromTaskUseCase;
use App\Tests\DatabaseTestCase;

final class AssetDetachFromTaskUseCaseTest extends DatabaseTestCase
{
    public function testDeletesAssetWhenLastTaskDetached(): void
    {
        $user = $this->bed->seedDefaultUser();
        $task = $this->bed->createTask(ownerId: $user->getId(), name: 'Build feature');
        $asset = $this->bed->createAssetForTask($task->getId(), $user->getId(), 'Laptop', 999.99);
        $assetId = $asset->id;

        $detachAsset = $this->bed->get(AssetDetachFromTaskUseCase::class);

        $detachAsset->execute(
            userId: $user->getId(),
            taskId: $task->getId(),
            assetId: $assetId,
        );

        $this->bed->clear();
        $this->assertNull($this->bed->findAssetById($assetId));
    }

    public function testKeepsAssetWhenOtherTasksRemain(): void
    {
        $user = $this->bed->seedDefaultUser();
        $firstTask = $this->bed->createTask(ownerId: $user->getId(), name: 'First task');
        $secondTask = $this->bed->createTask(ownerId: $user->getId(), name: 'Second task');
        $asset = $this->bed->createAssetForTask($firstTask->getId(), $user->getId(), 'Shared server', 2500, AssetTypeEnum::Virtual);
        $this->bed->linkAssetToTask($asset, $secondTask->getId());

        $detachAsset = $this->bed->get(AssetDetachFromTaskUseCase::class);

        $detachAsset->execute(
            userId: $user->getId(),
            taskId: $firstTask->getId(),
            assetId: $asset->id,
        );

        $this->bed->clear();
        $persisted = $this->bed->findAssetById($asset->id);
        $this->assertNotNull($persisted);
        $view = $this->bed->assetRepository()->findView($persisted->id);
        $this->assertNotNull($view);
        $this->assertSame([$secondTask->getId()], $view->taskIds);
    }

    public function testRejectsDetachByNonOwner(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $other = $this->bed->createUser();
        $task = $this->bed->createTask(ownerId: $owner->getId(), name: 'Shared task');
        $asset = $this->bed->createAssetForTask($task->getId(), $owner->getId(), 'Laptop', 999.99);

        $this->expectException(UnauthorizedAssetAccessException::class);

        $this->bed->get(AssetDetachFromTaskUseCase::class)->execute(
            userId: $other->getId(),
            taskId: $task->getId(),
            assetId: $asset->id,
        );
    }
}

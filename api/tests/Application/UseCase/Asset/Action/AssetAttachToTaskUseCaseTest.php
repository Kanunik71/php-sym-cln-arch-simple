<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Asset\Action;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Model\Task\Action\TaskChangeStatusModel;
use App\Application\UseCase\Asset\Action\AssetAttachToTaskUseCase;
use App\Application\UseCase\Asset\Query\AssetQueryUseCase;
use App\Application\UseCase\Task\Action\TaskChangeStatusUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Model\AssertsAssetModelTrait;

final class AssetAttachToTaskUseCaseTest extends DatabaseTestCase
{
    use AssertsAssetModelTrait;

    public function testAttachesExistingAssetAndInProgressFollowsStatuses(): void
    {
        $user = $this->bed->seedDefaultUser();
        $activeTask = $this->bed->createActiveTask($user->getId(), 'Active task', 60);
        $finishedTask = $this->bed->createFinishedTask($user->getId(), 'Finished task', 30);
        $asset = $this->bed->createAssetForTask(
            $activeTask->getId(),
            $user->getId(),
            'Shared server',
            2500,
            AssetTypeEnum::Virtual,
        );

        $attachAsset = $this->bed->get(AssetAttachToTaskUseCase::class);

        $attachAsset->execute(
            userId: $user->getId(),
            taskId: $finishedTask->getId(),
            assetId: $asset->id,
        );

        $linked = $this->bed->assetRepository()->findView($asset->id);
        $this->assertNotNull($linked);

        $this->assertSame([$activeTask->getId(), $finishedTask->getId()], $linked->taskIds);
        $this->assertTrue($linked->inProgress);

        $this->bed->clear();
        $persisted = $this->bed->findAssetById($asset->id);
        $this->assertNotNull($persisted);
        $this->assertAssetModelMatches($persisted, $linked, [$activeTask->getId(), $finishedTask->getId()]);

        $changeTaskStatus = $this->bed->get(TaskChangeStatusUseCase::class);
        $changeTaskStatus->execute(
            new TaskChangeStatusModel(status: TaskStatusEnum::Canceled, cancelReason: 'No longer needed'),
            taskId: $activeTask->getId(),
            userId: $user->getId(),
        );

        $getAsset = $this->bed->get(AssetQueryUseCase::class);
        $afterCancel = $getAsset->execute(
            userId: $user->getId(),
            assetId: $asset->id,
        );

        $this->assertFalse($afterCancel->inProgress);
    }

    public function testAttachAssetIsIdempotent(): void
    {
        $user = $this->bed->seedDefaultUser();
        $task = $this->bed->createActiveTask($user->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($task->getId(), $user->getId(), 'Laptop', 1000.0);

        $attachAsset = $this->bed->get(AssetAttachToTaskUseCase::class);

        $attachAsset->execute(userId: $user->getId(), taskId: $task->getId(), assetId: $asset->id);
        $attachAsset->execute(userId: $user->getId(), taskId: $task->getId(), assetId: $asset->id);

        $view = $this->bed->assetRepository()->findView($asset->id);
        $this->assertNotNull($view);
        $this->assertSame([$task->getId()], $view->taskIds);

        $this->bed->clear();
        $persisted = $this->bed->findAssetById($asset->id);
        $this->assertNotNull($persisted);
        $this->assertAssetModelMatches($persisted, $view, [$task->getId()]);
    }
}

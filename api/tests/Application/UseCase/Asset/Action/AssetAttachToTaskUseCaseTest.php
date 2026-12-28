<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Asset\Action;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Exception\Task\TaskNotFoundException;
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
        $accountId = $this->bed->createAccountFor($user->getId());
        $activeTask = $this->bed->createActiveTask($accountId, $user->getId(), 'Active task', 60);
        $finishedTask = $this->bed->createFinishedTask($accountId, $user->getId(), 'Finished task', 30);
        $asset = $this->bed->createAssetForTask(
            $accountId,
            $activeTask->getId(),
            $user->getId(),
            'Shared server',
            2500,
            AssetTypeEnum::Virtual,
        );

        $attachAsset = $this->bed->get(AssetAttachToTaskUseCase::class);

        $attachAsset->execute(
            userId: $user->getId(),
            accountId: $accountId,
            taskId: $finishedTask->getId(),
            assetId: $asset->id,
        );

        $linked = $this->bed->assetRepository()->findView($asset->id, $accountId);
        $this->assertNotNull($linked);

        $this->assertSame([$activeTask->getId(), $finishedTask->getId()], $linked->taskIds);
        $this->assertTrue($linked->inProgress);

        $this->bed->clear();
        $persisted = $this->bed->findAssetById($asset->id, $accountId);
        $this->assertNotNull($persisted);
        $this->assertAssetModelMatches($persisted, $linked, [$activeTask->getId(), $finishedTask->getId()]);

        $changeTaskStatus = $this->bed->get(TaskChangeStatusUseCase::class);
        $changeTaskStatus->execute(
            new TaskChangeStatusModel(status: TaskStatusEnum::Canceled, cancelReason: 'No longer needed'),
            taskId: $activeTask->getId(),
            userId: $user->getId(),
            accountId: $accountId,
        );

        $getAsset = $this->bed->get(AssetQueryUseCase::class);
        $afterCancel = $getAsset->execute(
            userId: $user->getId(),
            assetId: $asset->id,
            accountId: $accountId,
        );

        $this->assertFalse($afterCancel->inProgress);
    }

    public function testAttachAssetIsIdempotent(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createActiveTask($accountId, $user->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $user->getId(), 'Laptop', 1000.0);

        $attachAsset = $this->bed->get(AssetAttachToTaskUseCase::class);

        $attachAsset->execute(
            userId: $user->getId(),
            accountId: $accountId,
            taskId: $task->getId(),
            assetId: $asset->id,
        );
        $attachAsset->execute(
            userId: $user->getId(),
            accountId: $accountId,
            taskId: $task->getId(),
            assetId: $asset->id,
        );

        $view = $this->bed->assetRepository()->findView($asset->id, $accountId);
        $this->assertNotNull($view);
        $this->assertSame([$task->getId()], $view->taskIds);

        $this->bed->clear();
        $persisted = $this->bed->findAssetById($asset->id, $accountId);
        $this->assertNotNull($persisted);
        $this->assertAssetModelMatches($persisted, $view, [$task->getId()]);
    }

    public function testAttachRejectsTaskFromAnotherAccount(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $foreignTask = $this->bed->createTask($otherAccountId, $user->getId(), 'Foreign task');
        $asset = $this->bed->createAsset(accountId: $accountId, ownerId: $user->getId());

        $this->expectException(TaskNotFoundException::class);

        $this->bed->get(AssetAttachToTaskUseCase::class)->execute(
            userId: $user->getId(),
            accountId: $accountId,
            taskId: $foreignTask->getId(),
            assetId: $asset->id,
        );
    }

    public function testAttachRejectsAssetFromAnotherAccount(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $task = $this->bed->createTask($accountId, $user->getId(), 'Task');
        $foreignAsset = $this->bed->createAsset(accountId: $otherAccountId, ownerId: $user->getId());

        $this->expectException(AssetNotFoundException::class);

        $this->bed->get(AssetAttachToTaskUseCase::class)->execute(
            userId: $user->getId(),
            accountId: $accountId,
            taskId: $task->getId(),
            assetId: $foreignAsset->id,
        );
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Asset\Action;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Exception\Asset\UnauthorizedAssetAccessException;
use App\Application\Model\Task\TaskUserModel;
use App\Application\UseCase\Asset\Action\AssetDetachFromTaskUseCase;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;

final class AssetDetachFromTaskUseCaseTest extends DatabaseTestCase
{
    public function testDetachesLastTaskAndKeepsAsset(): void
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
        $this->assertNotNull($this->bed->findAssetById($assetId));
        $view = $this->bed->assetRepository()->findView($assetId);
        $this->assertNotNull($view);
        $this->assertSame([], $view->taskIds);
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

    public function testDetachIsNoOpWhenLinkIsAbsent(): void
    {
        $user = $this->bed->seedDefaultUser();
        $linkedTask = $this->bed->createTask(ownerId: $user->getId(), name: 'Linked task');
        $otherTask = $this->bed->createTask(ownerId: $user->getId(), name: 'Other task');
        $asset = $this->bed->createAssetForTask($linkedTask->getId(), $user->getId(), 'Laptop', 999.99);

        $this->bed->get(AssetDetachFromTaskUseCase::class)->execute(
            userId: $user->getId(),
            taskId: $otherTask->getId(),
            assetId: $asset->id,
        );

        $this->bed->clear();
        $this->assertNotNull($this->bed->findAssetById($asset->id));
        $view = $this->bed->assetRepository()->findView($asset->id);
        $this->assertNotNull($view);
        $this->assertSame([$linkedTask->getId()], $view->taskIds);
    }

    public function testDetachDoesNotDeleteStandaloneAsset(): void
    {
        $user = $this->bed->seedDefaultUser();
        $task = $this->bed->createTask(ownerId: $user->getId(), name: 'Task');
        $asset = $this->bed->createAsset(ownerId: $user->getId(), name: 'Standalone');

        $this->bed->get(AssetDetachFromTaskUseCase::class)->execute(
            userId: $user->getId(),
            taskId: $task->getId(),
            assetId: $asset->id,
        );

        $this->bed->clear();
        $this->assertNotNull($this->bed->findAssetById($asset->id));
    }

    public function testDetachDoesNotRequireTaskAccess(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $other = $this->bed->createUser();
        $task = $this->bed->createTask(
            ownerId: $other->getId(),
            name: 'Restricted task',
            users: [TaskUserModel::create($other->getId(), TaskUserStatusEnum::Active)],
        );
        $asset = $this->bed->createAssetForTask($task->getId(), $owner->getId(), 'Laptop', 999.99);

        $this->bed->get(AssetDetachFromTaskUseCase::class)->execute(
            userId: $owner->getId(),
            taskId: $task->getId(),
            assetId: $asset->id,
        );

        $this->bed->clear();
        $this->assertNotNull($this->bed->findAssetById($asset->id));
        $view = $this->bed->assetRepository()->findView($asset->id);
        $this->assertNotNull($view);
        $this->assertSame([], $view->taskIds);
    }

    public function testDetachWithMissingTaskIsNoOp(): void
    {
        $user = $this->bed->seedDefaultUser();
        $asset = $this->bed->createAsset(ownerId: $user->getId(), name: 'Standalone');

        $this->bed->get(AssetDetachFromTaskUseCase::class)->execute(
            userId: $user->getId(),
            taskId: UidUtils::nil(),
            assetId: $asset->id,
        );

        $this->bed->clear();
        $this->assertNotNull($this->bed->findAssetById($asset->id));
    }
}

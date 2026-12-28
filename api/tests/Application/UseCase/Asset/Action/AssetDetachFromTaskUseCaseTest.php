<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Asset\Action;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Enum\Task\TaskUserStatusEnum;
use App\Application\Exception\Asset\AssetNotFoundException;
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
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $user->getId(), 'Laptop', 999.99);
        $assetId = $asset->id;

        $detachAsset = $this->bed->get(AssetDetachFromTaskUseCase::class);

        $detachAsset->execute(
            userId: $user->getId(),
            accountId: $accountId,
            taskId: $task->getId(),
            assetId: $assetId,
        );

        $this->bed->clear();
        $this->assertNotNull($this->bed->findAssetById($assetId, $accountId));
        $view = $this->bed->assetRepository()->findView($assetId, $accountId);
        $this->assertNotNull($view);
        $this->assertSame([], $view->taskIds);
    }

    public function testKeepsAssetWhenOtherTasksRemain(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $firstTask = $this->bed->createTask($accountId, $user->getId(), 'First task');
        $secondTask = $this->bed->createTask($accountId, $user->getId(), 'Second task');
        $asset = $this->bed->createAssetForTask($accountId, $firstTask->getId(), $user->getId(), 'Shared server', 2500, AssetTypeEnum::Virtual);
        $this->bed->linkAssetToTask($asset, $secondTask->getId());

        $detachAsset = $this->bed->get(AssetDetachFromTaskUseCase::class);

        $detachAsset->execute(
            userId: $user->getId(),
            accountId: $accountId,
            taskId: $firstTask->getId(),
            assetId: $asset->id,
        );

        $this->bed->clear();
        $persisted = $this->bed->findAssetById($asset->id, $accountId);
        $this->assertNotNull($persisted);
        $view = $this->bed->assetRepository()->findView($persisted->id, $accountId);
        $this->assertNotNull($view);
        $this->assertSame([$secondTask->getId()], $view->taskIds);
    }

    public function testRejectsDetachByNonOwner(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $other = $this->bed->createUser();
        $this->bed->addAccountMember($accountId, $other->getId());
        $task = $this->bed->createTask($accountId, $owner->getId(), 'Shared task');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $owner->getId(), 'Laptop', 999.99);

        $this->expectException(UnauthorizedAssetAccessException::class);

        $this->bed->get(AssetDetachFromTaskUseCase::class)->execute(
            userId: $other->getId(),
            accountId: $accountId,
            taskId: $task->getId(),
            assetId: $asset->id,
        );
    }

    public function testDetachIsNoOpWhenLinkIsAbsent(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $linkedTask = $this->bed->createTask($accountId, $user->getId(), 'Linked task');
        $otherTask = $this->bed->createTask($accountId, $user->getId(), 'Other task');
        $asset = $this->bed->createAssetForTask($accountId, $linkedTask->getId(), $user->getId(), 'Laptop', 999.99);

        $this->bed->get(AssetDetachFromTaskUseCase::class)->execute(
            userId: $user->getId(),
            accountId: $accountId,
            taskId: $otherTask->getId(),
            assetId: $asset->id,
        );

        $this->bed->clear();
        $this->assertNotNull($this->bed->findAssetById($asset->id, $accountId));
        $view = $this->bed->assetRepository()->findView($asset->id, $accountId);
        $this->assertNotNull($view);
        $this->assertSame([$linkedTask->getId()], $view->taskIds);
    }

    public function testDetachDoesNotDeleteStandaloneAsset(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Task');
        $asset = $this->bed->createAsset(accountId: $accountId, ownerId: $user->getId(), name: 'Standalone');

        $this->bed->get(AssetDetachFromTaskUseCase::class)->execute(
            userId: $user->getId(),
            accountId: $accountId,
            taskId: $task->getId(),
            assetId: $asset->id,
        );

        $this->bed->clear();
        $this->assertNotNull($this->bed->findAssetById($asset->id, $accountId));
    }

    public function testDetachDoesNotRequireTaskAccess(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($owner->getId());
        $other = $this->bed->createUser();
        $this->bed->addAccountMember($accountId, $other->getId());
        $task = $this->bed->createTask(
            $accountId,
            $other->getId(),
            'Restricted task',
            users: [TaskUserModel::create($other->getId(), TaskUserStatusEnum::Active)],
        );
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $owner->getId(), 'Laptop', 999.99);

        $this->bed->get(AssetDetachFromTaskUseCase::class)->execute(
            userId: $owner->getId(),
            accountId: $accountId,
            taskId: $task->getId(),
            assetId: $asset->id,
        );

        $this->bed->clear();
        $this->assertNotNull($this->bed->findAssetById($asset->id, $accountId));
        $view = $this->bed->assetRepository()->findView($asset->id, $accountId);
        $this->assertNotNull($view);
        $this->assertSame([], $view->taskIds);
    }

    public function testDetachWithMissingTaskIsNoOp(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $asset = $this->bed->createAsset(accountId: $accountId, ownerId: $user->getId(), name: 'Standalone');

        $this->bed->get(AssetDetachFromTaskUseCase::class)->execute(
            userId: $user->getId(),
            accountId: $accountId,
            taskId: UidUtils::nil(),
            assetId: $asset->id,
        );

        $this->bed->clear();
        $this->assertNotNull($this->bed->findAssetById($asset->id, $accountId));
    }

    public function testDetachWithTaskFromAnotherAccountIsNoOp(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $foreignTask = $this->bed->createTask($otherAccountId, $user->getId(), 'Foreign task');
        $asset = $this->bed->createAsset(accountId: $accountId, ownerId: $user->getId(), name: 'Standalone');

        $this->bed->get(AssetDetachFromTaskUseCase::class)->execute(
            userId: $user->getId(),
            accountId: $accountId,
            taskId: $foreignTask->getId(),
            assetId: $asset->id,
        );

        $this->bed->clear();
        $this->assertNotNull($this->bed->findAssetById($asset->id, $accountId));
    }

    public function testDetachRejectsAssetFromAnotherAccount(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $task = $this->bed->createTask($accountId, $user->getId(), 'Task');
        $asset = $this->bed->createAsset(accountId: $otherAccountId, ownerId: $user->getId());

        $this->expectException(AssetNotFoundException::class);

        $this->bed->get(AssetDetachFromTaskUseCase::class)->execute(
            userId: $user->getId(),
            accountId: $accountId,
            taskId: $task->getId(),
            assetId: $asset->id,
        );
    }
}

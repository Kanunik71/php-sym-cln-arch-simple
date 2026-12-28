<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Asset\Query;

use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\UseCase\Asset\Query\AssetListTaskQueryUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Model\AssertsAssetModelTrait;

final class AssetListTaskQueryUseCaseTest extends DatabaseTestCase
{
    use AssertsAssetModelTrait;

    public function testReturnsMappedAssets(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $user->getId(), 'Laptop', 999.99);
        $taskId = $task->getId();
        $assetId = $asset->id;

        $this->bed->clear();

        $listTaskAssets = $this->bed->get(AssetListTaskQueryUseCase::class);

        $assets = $listTaskAssets->execute(
            userId: $user->getId(),
            accountId: $accountId,
            taskId: $taskId,
        );

        $this->assertCount(1, $assets);
        $this->assertSame('Laptop', $assets[0]->name);
        $this->assertSame($assetId, $assets[0]->id);
    }

    public function testRejectsTaskFromAnotherAccount(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $task = $this->bed->createTask($otherAccountId, $user->getId(), 'Foreign task');
        $foreignAsset = $this->bed->createAsset(accountId: $otherAccountId, ownerId: $user->getId());
        $this->bed->run(fn () => $this->bed->assetTaskLink()->attach($foreignAsset->id, $task->getId()));

        $this->expectException(TaskNotFoundException::class);

        $this->bed->get(AssetListTaskQueryUseCase::class)->execute(
            userId: $user->getId(),
            accountId: $accountId,
            taskId: $task->getId(),
        );
    }
}

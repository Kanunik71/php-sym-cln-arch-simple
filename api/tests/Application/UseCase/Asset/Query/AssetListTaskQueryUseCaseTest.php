<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Asset\Query;

use App\Application\Exception\Task\TaskNotFoundException;
use App\Application\UseCase\Asset\Query\AssetListTaskQueryUseCase;
use App\Shared\Utils\UidUtils;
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
        $this->assertAssetModelMatches($asset, $assets[0], [$taskId]);
    }

    public function testReturnsDeletedOwnerTombstone(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createActiveTask($accountId, $user->getId(), 'Build feature');
        $deletedOwner = $this->bed->createUser(email: 'deleted@example.com', fname: 'Old', lname: 'Owner');
        $deletedOwnerAsset = $this->bed->createAssetForTask($accountId, $task->getId(), $deletedOwner->getId(), 'Deleted owner asset');
        $missingOwnerId = UidUtils::generateString();
        $missingOwnerAsset = $this->bed->createAssetForTask($accountId, $task->getId(), $missingOwnerId, 'Missing owner asset');
        $this->bed->run(fn () => $this->bed->userRepository()->delete($deletedOwner));
        $this->bed->clear();

        $assets = $this->bed->get(AssetListTaskQueryUseCase::class)->execute(
            userId: $user->getId(),
            accountId: $accountId,
            taskId: $task->getId(),
        );

        $assetsById = [];
        foreach ($assets as $asset) {
            $assetsById[$asset->id] = $asset;
        }

        $expected = [
            $deletedOwnerAsset->id => $deletedOwner->getId(),
            $missingOwnerAsset->id => $missingOwnerId,
        ];

        foreach ($expected as $assetId => $ownerId) {
            $asset = $assetsById[$assetId] ?? self::fail(sprintf('Asset "%s" not found.', $assetId));
            $this->assertSame($ownerId, $asset->owner->id);
            $this->assertSame('Deleted', $asset->owner->displayName);
            $this->assertNull($asset->owner->email);
            $this->assertNull($asset->owner->avatar);
            $this->assertTrue($asset->owner->deleted);
        }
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

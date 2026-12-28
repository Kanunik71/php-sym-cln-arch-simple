<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Asset\Query;

use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\UseCase\Asset\Query\AssetQueryUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Model\AssertsAssetDetailModelTrait;

final class AssetQueryUseCaseTest extends DatabaseTestCase
{
    use AssertsAssetDetailModelTrait;

    public function testReturnsMappedAssetDetail(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $user->getId(), 'Laptop', 999.99);

        $getAsset = $this->bed->get(AssetQueryUseCase::class);

        $result = $getAsset->execute(
            userId: $user->getId(),
            assetId: $asset->id,
            accountId: $accountId,
        );

        $this->assertSame($asset->id, $result->id);
        $this->assertSame('Laptop', $result->name);
        $this->assertAssetDetailModelMatches($asset, $result, $task);
    }

    public function testDoesNotFindAssetFromAnotherAccount(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $asset = $this->bed->createAsset(accountId: $otherAccountId, ownerId: $user->getId());

        $this->expectException(AssetNotFoundException::class);

        $this->bed->get(AssetQueryUseCase::class)->execute(
            userId: $user->getId(),
            assetId: $asset->id,
            accountId: $accountId,
        );
    }
}

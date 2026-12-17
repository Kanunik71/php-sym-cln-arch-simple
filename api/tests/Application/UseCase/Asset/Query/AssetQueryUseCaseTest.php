<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Asset\Query;

use App\Application\UseCase\Asset\Query\AssetQueryUseCase;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Model\AssertsAssetDetailModelTrait;

final class AssetQueryUseCaseTest extends DatabaseTestCase
{
    use AssertsAssetDetailModelTrait;

    public function testReturnsMappedAssetDetail(): void
    {
        $user = $this->bed->seedDefaultUser();
        $task = $this->bed->createTask(ownerId: $user->getId(), name: 'Build feature');
        $asset = $this->bed->createAssetForTask($task->getId(), $user->getId(), 'Laptop', 999.99);

        $getAsset = $this->bed->get(AssetQueryUseCase::class);

        $result = $getAsset->execute(
            userId: $user->getId(),
            assetId: $asset->id,
        );

        $this->assertSame($asset->id, $result->id);
        $this->assertSame('Laptop', $result->name);
        $this->assertAssetDetailModelMatches($asset, $result, $task);
    }
}

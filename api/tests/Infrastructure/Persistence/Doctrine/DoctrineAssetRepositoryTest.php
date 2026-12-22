<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;

final class DoctrineAssetRepositoryTest extends DatabaseTestCase
{
    public function testDeleteByIdsDeletesOnlyGivenAssets(): void
    {
        $user = $this->bed->seedDefaultUser();
        $other = $this->bed->createUser();
        $task = $this->bed->createTask(ownerId: $user->getId(), name: 'Task');
        $first = $this->bed->createAsset(
            ownerId: $user->getId(),
            name: 'First',
            taskIds: [$task->getId()],
        );
        $second = $this->bed->createAsset(ownerId: $user->getId(), name: 'Second');
        $foreign = $this->bed->createAsset(ownerId: $other->getId(), name: 'Foreign');

        $this->bed->run(function () use ($first, $second): void {
            $this->bed->assetRepository()->deleteByIds([
                $first->id,
                $second->id,
                UidUtils::nil(),
            ]);
        });

        $this->bed->clear();
        self::assertNull($this->bed->findAssetById($first->id));
        self::assertNull($this->bed->findAssetById($second->id));
        self::assertNotNull($this->bed->findAssetById($foreign->id));
    }
}

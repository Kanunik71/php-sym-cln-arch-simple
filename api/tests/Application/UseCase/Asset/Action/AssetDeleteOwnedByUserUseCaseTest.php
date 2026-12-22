<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Asset\Action;

use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\Asset\Lifecycle\AssetLifecycleService;
use App\Application\UseCase\Asset\Action\AssetDeleteOwnedByUserUseCase;
use App\Infrastructure\Persistence\Doctrine\Entity\OutboxMessageEntity;
use App\Tests\DatabaseTestCase;
use Doctrine\ORM\EntityManagerInterface;

final class AssetDeleteOwnedByUserUseCaseTest extends DatabaseTestCase
{
    public function testDeletesOwnedAssetsInBatchesAndQueuesDetachedFiles(): void
    {
        $user = $this->bed->seedDefaultUser();
        $other = $this->bed->createUser();
        $sharedFile = $this->bed->uploadTmpImage($user->getId());
        $secondFile = $this->bed->uploadTmpImage($user->getId());
        $foreignFile = $this->bed->uploadTmpImage($other->getId());

        $first = $this->bed->createAsset(
            ownerId: $user->getId(),
            name: 'First',
            imageFileIds: [$sharedFile->id, $secondFile->id],
        );
        $second = $this->bed->createAsset(
            ownerId: $user->getId(),
            name: 'Second',
            imageFileIds: [$sharedFile->id],
        );
        $foreign = $this->bed->createAsset(
            ownerId: $other->getId(),
            name: 'Foreign',
            imageFileIds: [$foreignFile->id],
        );

        $cleanup = new AssetDeleteOwnedByUserUseCase(
            assetRepository: $this->bed->assetRepository(),
            assetLifecycleService: $this->bed->get(AssetLifecycleService::class),
            transactionManager: $this->bed->get(TransactionManagerInterface::class),
            batchSize: 2,
            batchJitterMs: 0,
        );
        $cleanup->execute($user->getId());

        $this->bed->clear();
        self::assertNull($this->bed->findAssetById($first->id));
        self::assertNull($this->bed->findAssetById($second->id));
        self::assertNotNull($this->bed->findAssetById($foreign->id));

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $outboxCount = $connection->fetchOne(strtr(
            'SELECT COUNT(*) FROM {table}',
            ['{table}' => OutboxMessageEntity::TABLE],
        ));
        if (!is_int($outboxCount) && !is_string($outboxCount)) {
            self::fail('outbox_messages count must be an int or a string.');
        }
        self::assertSame('2', (string) $outboxCount, 'One FileDetachedEvent per unique file id in the batch.');
    }

    public function testProcessesAllAssetBatches(): void
    {
        $user = $this->bed->seedDefaultUser();
        $other = $this->bed->createUser();
        $assets = [];
        for ($i = 0; $i < 3; ++$i) {
            $assets[] = $this->bed->createAsset(ownerId: $user->getId(), name: 'Owned '.$i);
        }
        $foreign = $this->bed->createAsset(ownerId: $other->getId(), name: 'Foreign');

        $cleanup = new AssetDeleteOwnedByUserUseCase(
            assetRepository: $this->bed->assetRepository(),
            assetLifecycleService: $this->bed->get(AssetLifecycleService::class),
            transactionManager: $this->bed->get(TransactionManagerInterface::class),
            batchSize: 1,
            batchJitterMs: 0,
        );
        $cleanup->execute($user->getId());

        $this->bed->clear();
        foreach ($assets as $asset) {
            self::assertNull($this->bed->findAssetById($asset->id));
        }
        self::assertNotNull($this->bed->findAssetById($foreign->id));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Application\Service\Asset\Lifecycle;

use App\Application\Port\Asset\AssetLockInterface;
use App\Application\Service\Asset\Lifecycle\AssetLifecycleService;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\IntValueTrait;
use App\Tests\Support\Trait\Tool\SqlQueryCaptureTrait;
use Doctrine\ORM\EntityManagerInterface;
use LogicException;

final class AssetLifecycleServiceTest extends DatabaseTestCase
{
    use IntValueTrait;
    use SqlQueryCaptureTrait;

    public function testDeletesLockedAsset(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            name: 'Laptop',
            taskIds: [$task->getId()],
            imageFileIds: [$file->id],
        );
        $assetId = $asset->id;

        $lifecycle = $this->bed->get(AssetLifecycleService::class);
        $assetLock = $this->bed->get(AssetLockInterface::class);

        $this->bed->run(function () use ($assetLock, $lifecycle, $assetId): void {
            $locked = $assetLock->lockForUpdateByIds([$assetId])[$assetId]
                ?? throw new LogicException('Seeded asset is missing.');

            $lifecycle->deleteBatch([$locked->id]);
        });
        $this->bed->relayOutbox();

        $this->bed->clear();
        $this->assertNull($this->bed->findAssetById($assetId, $accountId));
        $this->assertSame([], $this->bed->assetImageLink()->listImageFileIds($assetId));

        $connection = $this->bed->get(EntityManagerInterface::class)->getConnection();
        $platform = $connection->getDatabasePlatform();
        $taskLinks = $connection->fetchOne(
            strtr(
                'SELECT COUNT(*) FROM {table} WHERE {asset_id} = :assetId',
                [
                    '{table}' => AssetEntity::JOIN_TABLE_TASK,
                    '{asset_id}' => AssetEntity::JOIN_COLUMN_ASSET_ID,
                ],
            ),
            ['assetId' => DoctrineUuidUtils::toDatabaseValue($assetId, $platform)],
            ['assetId' => DoctrineUuidUtils::bindingType()],
        );
        $this->assertSame(0, self::intValue($taskLinks));

        $deletedAt = $connection->fetchOne(
            strtr(
                'SELECT {deleted_at} FROM {table} WHERE {id} = :id',
                [
                    '{deleted_at}' => AssetEntity::COLUMN_DELETED_AT,
                    '{table}' => AssetEntity::TABLE,
                    '{id}' => AssetEntity::COLUMN_ID,
                ],
            ),
            ['id' => DoctrineUuidUtils::toDatabaseValue($assetId, $platform)],
            ['id' => DoctrineUuidUtils::bindingType()],
        );
        self::assertNotNull($deletedAt);
    }

    public function testLocksAssetRootBeforeLinkRows(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            name: 'Laptop',
            taskIds: [$task->getId()],
            imageFileIds: [$file->id],
        );
        $assetId = $asset->id;

        $lifecycle = $this->bed->get(AssetLifecycleService::class);

        $statements = $this->bed->run(
            fn (): array => $this->captureSql(
                fn () => $lifecycle->deleteBatch([$assetId]),
            ),
        );

        $this->assertSqlOrder($statements, [
            'UPDATE assets',
            'DELETE FROM asset_task',
            'DELETE FROM asset_file',
            'INSERT INTO outbox_messages',
        ]);
    }
}

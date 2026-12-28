<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Asset\Action;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\UseCase\Asset\Action\AssetCreateUseCase;
use App\Application\UseCase\Asset\Action\AssetDeleteUseCase;
use App\Application\UseCase\File\Action\FileDeleteUnreferencedUseCase;
use App\Application\ValueObject\Common\MoneyVo;
use App\Infrastructure\Persistence\Doctrine\Entity\AssetEntity;
use App\Infrastructure\Persistence\Doctrine\Utils\DoctrineUuidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\IntValueTrait;
use Doctrine\ORM\EntityManagerInterface;

final class AssetDeleteUseCaseTest extends DatabaseTestCase
{
    use IntValueTrait;

    public function testDeletesAsset(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $user->getId(), 'Laptop', 999.99);
        $assetId = $asset->id;

        $deleteAsset = $this->bed->get(AssetDeleteUseCase::class);

        $deleteAsset->execute(
            userId: $user->getId(),
            assetId: $assetId,
            accountId: $accountId,
        );

        $this->bed->clear();
        $this->assertNull($this->bed->findAssetById($assetId, $accountId));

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
        self::assertNotNull($deletedAt, 'Asset must be soft-deleted, keeping the row for retention.');
    }

    public function testSoftDeletesImageAndKeepsStorageUntilRetention(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            taskIds: [$task->getId()],
            imageFileIds: [$file->id],
        );

        $storage = $this->bed->get(FileStorageInterface::class);
        $storageKey = FileModel::storageKey($file->id);
        self::assertTrue($storage->exists($storageKey));

        $this->bed->get(AssetDeleteUseCase::class)->execute(
            userId: $user->getId(),
            assetId: $asset->id,
            accountId: $accountId,
        );

        $this->bed->clear();
        $this->assertNull($this->bed->findAssetById($asset->id, $accountId));
        self::assertTrue($storage->exists($storageKey), 'Purge is deferred until retention cleanup.');

        $this->bed->get(FileDeleteUnreferencedUseCase::class)->execute($file->id);
        $this->bed->relayOutbox();
        self::assertNull($this->bed->findFileById($file->id), 'Unreferenced file is soft-deleted.');
        self::assertTrue($storage->exists($storageKey), 'Object stays in storage until retention purge.');
    }

    public function testKeepsSharedImageUntilLastAssetDeleted(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $createAsset = $this->bed->get(AssetCreateUseCase::class);
        $first = $createAsset->execute(
            new AssetCreateModel(
                name: 'Laptop',
                price: new MoneyVo(100.0),
                type: AssetTypeEnum::Physical,
                imageFileIds: [$file->id],
            ),
            userId: $user->getId(),
            accountId: $accountId,
        );
        $second = $createAsset->execute(
            new AssetCreateModel(
                name: 'Phone',
                price: new MoneyVo(50.0),
                type: AssetTypeEnum::Physical,
                imageFileIds: [$file->id],
            ),
            userId: $user->getId(),
            accountId: $accountId,
        );

        $deleteAsset = $this->bed->get(AssetDeleteUseCase::class);
        $deleteAsset->execute(userId: $user->getId(), assetId: $first->id, accountId: $accountId);
        $this->bed->get(FileDeleteUnreferencedUseCase::class)->execute($file->id);

        $this->bed->clear();
        self::assertNotNull($this->bed->findFileById($file->id));
        self::assertSame([$file->id], $this->bed->assetImageLink()->listImageFileIds($second->id));

        $deleteAsset->execute(userId: $user->getId(), assetId: $second->id, accountId: $accountId);
        $this->bed->get(FileDeleteUnreferencedUseCase::class)->execute($file->id);

        $this->bed->clear();
        self::assertNull($this->bed->findFileById($file->id));
    }
}

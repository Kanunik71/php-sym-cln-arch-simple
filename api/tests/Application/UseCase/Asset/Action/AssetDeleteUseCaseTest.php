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
        $task = $this->bed->createTask(ownerId: $user->getId(), name: 'Build feature');
        $asset = $this->bed->createAssetForTask($task->getId(), $user->getId(), 'Laptop', 999.99);
        $assetId = $asset->id;

        $deleteAsset = $this->bed->get(AssetDeleteUseCase::class);

        $deleteAsset->execute(
            userId: $user->getId(),
            assetId: $assetId,
        );

        $this->bed->clear();
        $this->assertNull($this->bed->findAssetById($assetId));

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
    }

    public function testPurgesImageStorageAfterTheDatabaseCommit(): void
    {
        $user = $this->bed->seedDefaultUser();
        $task = $this->bed->createTask(ownerId: $user->getId(), name: 'Build feature');
        $file = $this->bed->uploadTmpImage($user->getId());
        $asset = $this->bed->createAsset(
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
        );

        $this->bed->clear();
        $this->assertNull($this->bed->findAssetById($asset->id));
        self::assertTrue($storage->exists($storageKey), 'Purge is a durable intent, delivered by the relay.');

        $this->bed->get(FileDeleteUnreferencedUseCase::class)->execute($file->id);
        $this->bed->relayOutbox();
        self::assertFalse($storage->exists($storageKey));
        self::assertNull($this->bed->findFileById($file->id));
    }

    public function testKeepsSharedImageUntilLastAssetDeleted(): void
    {
        $user = $this->bed->seedDefaultUser();
        $file = $this->bed->uploadTmpImage($user->getId());
        $createAsset = $this->bed->get(AssetCreateUseCase::class);
        $first = $createAsset->execute(
            new AssetCreateModel(
                name: 'Laptop',
                price: new MoneyVo(100.0),
                type: AssetTypeEnum::Physical,
                imageFileIds: [$file->id],
            ),
            userId: $user->getId(),
        );
        $second = $createAsset->execute(
            new AssetCreateModel(
                name: 'Phone',
                price: new MoneyVo(50.0),
                type: AssetTypeEnum::Physical,
                imageFileIds: [$file->id],
            ),
            userId: $user->getId(),
        );

        $deleteAsset = $this->bed->get(AssetDeleteUseCase::class);
        $deleteAsset->execute(userId: $user->getId(), assetId: $first->id);
        $this->bed->get(FileDeleteUnreferencedUseCase::class)->execute($file->id);

        $this->bed->clear();
        self::assertNotNull($this->bed->findFileById($file->id));
        self::assertSame([$file->id], $this->bed->assetImageLink()->listImageFileIds($second->id));

        $deleteAsset->execute(userId: $user->getId(), assetId: $second->id);
        $this->bed->get(FileDeleteUnreferencedUseCase::class)->execute($file->id);

        $this->bed->clear();
        self::assertNull($this->bed->findFileById($file->id));
    }
}

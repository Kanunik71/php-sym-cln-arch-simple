<?php

declare(strict_types=1);

namespace App\Tests\Application\Service\Asset\Action;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\Asset\Action\AssetUpdateModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Model\File\FileModel;
use App\Application\Model\User\Action\UserUpdateModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Service\Asset\Action\AssetCreateService;
use App\Application\Service\Asset\Action\AssetUpdateService;
use App\Application\Service\File\Action\FileReleaseService;
use App\Application\Service\User\Action\UserUpdateService;
use App\Application\ValueObject\Common\MoneyVo;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Model\AssertsAssetModelTrait;

final class AssetUpdateServiceTest extends DatabaseTestCase
{
    use AssertsAssetModelTrait;

    public function testUpdatesAsset(): void
    {
        $user = $this->bed->seedDefaultUser();
        $task = $this->bed->createTask(ownerId: $user->getId(), name: 'Build feature');
        $asset = $this->bed->createAssetForTask($task->getId(), $user->getId(), 'Laptop', 999.99);

        $updateAsset = $this->bed->get(AssetUpdateService::class);

        $result = $updateAsset->execute(
            new AssetUpdateModel(name: 'Desktop', price: new MoneyVo(1299.99)),
            userId: $user->getId(),
            assetId: $asset->id,
        );

        $this->assertSame('Desktop', $result->name);
        $this->assertSame(1299.99, $result->price);

        $this->bed->clear();
        $persisted = $this->bed->findAssetById($asset->id);
        $this->assertNotNull($persisted);
        $this->assertAssetModelMatches($persisted, $result);
    }

    public function testKeepsImageSharedWithAnotherAsset(): void
    {
        $user = $this->bed->seedDefaultUser();
        $file = $this->bed->uploadTmpImage($user->getId());
        $createAsset = $this->bed->get(AssetCreateService::class);
        $first = $this->createAssetWithImage($createAsset, $user->getId(), 'Laptop', $file->id);
        $second = $this->createAssetWithImage($createAsset, $user->getId(), 'Phone', $file->id);

        $this->bed->get(AssetUpdateService::class)->execute(
            new AssetUpdateModel(name: $first->name, price: new MoneyVo($first->price), imageFileIds: []),
            userId: $user->getId(),
            assetId: $first->id,
        );
        $this->bed->get(FileReleaseService::class)->execute($file->id);

        $this->bed->clear();
        self::assertNotNull($this->bed->findFileById($file->id));
        self::assertSame([$file->id], $this->bed->assetRepository()->listFileIds($second->id));
        self::assertSame([], $this->bed->assetRepository()->listFileIds($first->id));
    }

    public function testDeletesImageWhenNoOtherAggregateReferencesIt(): void
    {
        $user = $this->bed->seedDefaultUser();
        $file = $this->bed->uploadTmpImage($user->getId());
        $createAsset = $this->bed->get(AssetCreateService::class);
        $first = $this->createAssetWithImage($createAsset, $user->getId(), 'Laptop', $file->id);
        $second = $this->createAssetWithImage($createAsset, $user->getId(), 'Phone', $file->id);
        $updateAsset = $this->bed->get(AssetUpdateService::class);

        $updateAsset->execute(
            new AssetUpdateModel(name: $first->name, price: new MoneyVo($first->price), imageFileIds: []),
            userId: $user->getId(),
            assetId: $first->id,
        );
        $updateAsset->execute(
            new AssetUpdateModel(name: $second->name, price: new MoneyVo($second->price), imageFileIds: []),
            userId: $user->getId(),
            assetId: $second->id,
        );
        $this->bed->get(FileReleaseService::class)->execute($file->id);

        $this->bed->clear();
        self::assertNull($this->bed->findFileById($file->id));

        $storage = $this->bed->get(FileStorageInterface::class);
        $storageKey = FileModel::storageKey($file->id);
        self::assertTrue($storage->exists($storageKey));

        $this->bed->relayOutbox();
        self::assertFalse($storage->exists($storageKey));
    }

    public function testKeepsImageReferencedByUserAvatar(): void
    {
        $user = $this->bed->seedDefaultUser();
        $file = $this->bed->uploadTmpImage($user->getId());
        $asset = $this->createAssetWithImage(
            $this->bed->get(AssetCreateService::class),
            $user->getId(),
            'Laptop',
            $file->id,
        );
        $updateUser = $this->bed->get(UserUpdateService::class);

        $updateUser->execute(
            new UserUpdateModel(
                fname: $user->getFname(),
                lname: $user->getLname(),
                avatarFileId: $file->id,
            ),
            userId: $user->getId(),
            currentUserId: $user->getId(),
        );

        $this->bed->get(AssetUpdateService::class)->execute(
            new AssetUpdateModel(name: $asset->name, price: new MoneyVo($asset->price), imageFileIds: []),
            userId: $user->getId(),
            assetId: $asset->id,
        );
        $this->bed->get(FileReleaseService::class)->execute($file->id);

        $this->bed->clear();
        self::assertNotNull($this->bed->findFileById($file->id));

        $updateUser->execute(
            new UserUpdateModel(
                fname: $user->getFname(),
                lname: $user->getLname(),
                avatarFileId: null,
            ),
            userId: $user->getId(),
            currentUserId: $user->getId(),
        );
        $this->bed->get(FileReleaseService::class)->execute($file->id);

        $this->bed->clear();
        self::assertNull($this->bed->findFileById($file->id));

        $storage = $this->bed->get(FileStorageInterface::class);
        $storageKey = FileModel::storageKey($file->id);
        $this->bed->relayOutbox();
        self::assertFalse($storage->exists($storageKey));
    }

    private function createAssetWithImage(
        AssetCreateService $createAsset,
        string $userId,
        string $name,
        string $fileId,
    ): AssetViewModel {
        return $createAsset->execute(
            new AssetCreateModel(
                name: $name,
                price: 100.0,
                type: AssetTypeEnum::Physical,
                imageFileIds: [$fileId],
            ),
            userId: $userId,
        );
    }
}

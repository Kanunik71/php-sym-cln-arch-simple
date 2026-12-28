<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\Asset\Action;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Exception\Asset\AssetNotFoundException;
use App\Application\Exception\FailureRoleEnum;
use App\Application\Exception\File\FileAlreadyAttachedException;
use App\Application\Exception\File\FileNotFoundException;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\Asset\Action\AssetUpdateModel;
use App\Application\Model\Asset\Read\AssetViewModel;
use App\Application\Model\File\FileModel;
use App\Application\Model\User\Action\UserUpdateModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\UseCase\Asset\Action\AssetCreateUseCase;
use App\Application\UseCase\Asset\Action\AssetUpdateUseCase;
use App\Application\UseCase\File\Action\FileDeleteUnreferencedUseCase;
use App\Application\UseCase\User\Action\UserUpdateUseCase;
use App\Application\ValueObject\Common\MoneyVo;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Model\AssertsAssetModelTrait;

final class AssetUpdateUseCaseTest extends DatabaseTestCase
{
    use AssertsAssetModelTrait;

    public function testUpdatesAsset(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $task = $this->bed->createTask($accountId, $user->getId(), 'Build feature');
        $asset = $this->bed->createAssetForTask($accountId, $task->getId(), $user->getId(), 'Laptop', 999.99);

        $updateAsset = $this->bed->get(AssetUpdateUseCase::class);

        $result = $updateAsset->execute(
            new AssetUpdateModel(name: 'Desktop', price: new MoneyVo(1299.99)),
            userId: $user->getId(),
            assetId: $asset->id,
            accountId: $accountId,
        );

        $this->assertSame('Desktop', $result->name);
        $this->assertSame(1299.99, $result->price);

        $this->bed->clear();
        $persisted = $this->bed->findAssetById($asset->id, $accountId);
        $this->assertNotNull($persisted);
        $this->assertAssetModelMatches($persisted, $result, [$task->getId()]);
    }

    public function testKeepsImageSharedWithAnotherAsset(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $createAsset = $this->bed->get(AssetCreateUseCase::class);
        $first = $this->createAssetWithImage($createAsset, $accountId, $user->getId(), 'Laptop', $file->id);
        $second = $this->createAssetWithImage($createAsset, $accountId, $user->getId(), 'Phone', $file->id);

        $this->bed->get(AssetUpdateUseCase::class)->execute(
            new AssetUpdateModel(name: $first->name, price: new MoneyVo($first->price), imageFileIds: []),
            userId: $user->getId(),
            assetId: $first->id,
            accountId: $accountId,
        );
        $this->bed->get(FileDeleteUnreferencedUseCase::class)->execute($file->id);

        $this->bed->clear();
        self::assertNotNull($this->bed->findFileById($file->id));
        self::assertSame([$file->id], $this->bed->assetImageLink()->listImageFileIds($second->id));
        self::assertSame([], $this->bed->assetImageLink()->listImageFileIds($first->id));
    }

    public function testSoftDeletesImageWhenNoOtherAggregateReferencesIt(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $createAsset = $this->bed->get(AssetCreateUseCase::class);
        $first = $this->createAssetWithImage($createAsset, $accountId, $user->getId(), 'Laptop', $file->id);
        $second = $this->createAssetWithImage($createAsset, $accountId, $user->getId(), 'Phone', $file->id);
        $updateAsset = $this->bed->get(AssetUpdateUseCase::class);

        $updateAsset->execute(
            new AssetUpdateModel(name: $first->name, price: new MoneyVo($first->price), imageFileIds: []),
            userId: $user->getId(),
            assetId: $first->id,
            accountId: $accountId,
        );
        $updateAsset->execute(
            new AssetUpdateModel(name: $second->name, price: new MoneyVo($second->price), imageFileIds: []),
            userId: $user->getId(),
            assetId: $second->id,
            accountId: $accountId,
        );
        $this->bed->get(FileDeleteUnreferencedUseCase::class)->execute($file->id);

        $this->bed->clear();
        self::assertNull($this->bed->findFileById($file->id));

        $storage = $this->bed->get(FileStorageInterface::class);
        $storageKey = FileModel::storageKey($file->id);
        self::assertTrue($storage->exists($storageKey), 'Soft delete keeps the object until retention purge.');

        $this->bed->relayOutbox();
        self::assertTrue($storage->exists($storageKey));
    }

    public function testRejectsAvatarFileAttachedToAsset(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $asset = $this->createAssetWithImage(
            $this->bed->get(AssetCreateUseCase::class),
            $accountId,
            $user->getId(),
            'Laptop',
            $file->id,
        );
        $updateUser = $this->bed->get(UserUpdateUseCase::class);

        try {
            $updateUser->execute(
                new UserUpdateModel(
                    fname: $user->getFname(),
                    lname: $user->getLname(),
                    avatarFileId: $file->id,
                ),
                userId: $user->getId(),
                currentUserId: $user->getId(),
                accountId: $accountId,
            );
            self::fail('File attached to an asset must not become an avatar.');
        } catch (FileAlreadyAttachedException $exception) {
            self::assertSame(FailureRoleEnum::UnprocessablePayload, $exception->getRole());
        }

        $this->bed->clear();
        $persisted = $this->bed->findFileById($file->id);
        self::assertNotNull($persisted);
        self::assertSame($accountId, $persisted->accountId);
        self::assertSame([$file->id], $this->bed->assetImageLink()->listImageFileIds($asset->id));
    }

    public function testReturnsNewMainImageAndKeepsRequestedImageOrder(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $first = $this->bed->uploadTmpImage($accountId, $user->getId());
        $second = $this->bed->uploadTmpImage($accountId, $user->getId());
        $third = $this->bed->uploadTmpImage($accountId, $user->getId());
        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            name: 'Laptop',
            imageFileIds: [$first->id, $second->id],
        );
        $updateAsset = $this->bed->get(AssetUpdateUseCase::class);

        $swapped = $updateAsset->execute(
            new AssetUpdateModel(
                name: $asset->name,
                price: $asset->price,
                imageFileIds: [$second->id, $first->id],
            ),
            userId: $user->getId(),
            assetId: $asset->id,
            accountId: $accountId,
        );

        self::assertNotNull($swapped->mainImage);
        self::assertSame($second->id, $swapped->mainImage->id);
        self::assertSame([$second->id, $first->id], $this->bed->assetImageLink()->listImageFileIds($asset->id));

        $withNewMain = $updateAsset->execute(
            new AssetUpdateModel(
                name: $asset->name,
                price: $asset->price,
                imageFileIds: [$third->id, $second->id],
            ),
            userId: $user->getId(),
            assetId: $asset->id,
            accountId: $accountId,
        );

        self::assertNotNull($withNewMain->mainImage);
        self::assertSame($third->id, $withNewMain->mainImage->id);

        $this->bed->clear();
        self::assertSame([$third->id, $second->id], $this->bed->assetImageLink()->listImageFileIds($asset->id));
        $detail = $this->bed->assetRepository()->findDetail($asset->id, $accountId);
        self::assertNotNull($detail);
        self::assertSame($third->id, $detail->images[0]->id);
        self::assertSame($second->id, $detail->images[1]->id);
    }

    public function testRejectsForeignAccountFileOnUpdate(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $asset = $this->bed->createAsset(accountId: $accountId, ownerId: $user->getId(), name: 'Laptop');
        $foreignFile = $this->bed->uploadTmpImage($otherAccountId, $user->getId());

        $updateAsset = $this->bed->get(AssetUpdateUseCase::class);

        try {
            $updateAsset->execute(
                new AssetUpdateModel(name: 'Desktop', price: new MoneyVo(100.0), imageFileIds: [$foreignFile->id]),
                userId: $user->getId(),
                assetId: $asset->id,
                accountId: $accountId,
            );
            self::fail('File from another account must be rejected.');
        } catch (FileNotFoundException) {
            // expected
        }

        self::assertSame([], $this->bed->assetImageLink()->listImageFileIds($asset->id));
    }

    public function testRejectsGlobalAvatarFileOnUpdate(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $asset = $this->bed->createAsset(accountId: $accountId, ownerId: $user->getId(), name: 'Laptop');
        $globalFile = $this->bed->uploadGlobalTmpImage($user->getId());

        $updateAsset = $this->bed->get(AssetUpdateUseCase::class);

        $this->expectException(FileNotFoundException::class);

        $updateAsset->execute(
            new AssetUpdateModel(name: 'Desktop', price: new MoneyVo(100.0), imageFileIds: [$globalFile->id]),
            userId: $user->getId(),
            assetId: $asset->id,
            accountId: $accountId,
        );
    }

    public function testDoesNotFindAssetFromAnotherAccount(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $otherAccountId = $this->bed->createAccountFor($user->getId(), 'Other account');
        $asset = $this->bed->createAsset(accountId: $otherAccountId, ownerId: $user->getId(), name: 'Laptop');

        $this->expectException(AssetNotFoundException::class);

        $this->bed->get(AssetUpdateUseCase::class)->execute(
            new AssetUpdateModel(name: 'Desktop', price: new MoneyVo(100.0)),
            userId: $user->getId(),
            assetId: $asset->id,
            accountId: $accountId,
        );
    }

    private function createAssetWithImage(
        AssetCreateUseCase $createAsset,
        string $accountId,
        string $userId,
        string $name,
        string $fileId,
    ): AssetViewModel {
        return $createAsset->execute(
            new AssetCreateModel(
                name: $name,
                price: new MoneyVo(100.0),
                type: AssetTypeEnum::Physical,
                imageFileIds: [$fileId],
            ),
            userId: $userId,
            accountId: $accountId,
        );
    }
}

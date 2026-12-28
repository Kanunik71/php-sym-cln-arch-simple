<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Application\Enum\File\FileStatusEnum;
use App\Tests\DatabaseTestCase;

final class DoctrineFileRepositoryTest extends DatabaseTestCase
{
    public function testGlobalFileIsVisibleByIdAndBecomesGlobalOnUpdate(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountA = $this->bed->createAccountFor($user->getId());
        $file = $this->bed->uploadTmpImage($accountA, $user->getId());
        $repository = $this->bed->fileRepository();

        self::assertNotNull($repository->findById($file->id));

        $global = $this->bed->run(fn () => $repository->update($file->asGlobalPermanent()));

        self::assertNull($global->accountId);
        self::assertSame(FileStatusEnum::Permanent, $global->status);
        self::assertNotNull($repository->findById($file->id));
    }

    public function testSoftDeletedFileIsHiddenFromGlobalLookup(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $repository = $this->bed->fileRepository();

        $this->bed->run(fn () => $repository->delete($file));
        $this->bed->clear();

        self::assertNull($repository->findById($file->id));
    }

    public function testIsAttachedToAssetAndIsReferenced(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $repository = $this->bed->fileRepository();

        self::assertFalse($repository->isAttachedToAsset($file->id));
        self::assertFalse($repository->isReferenced($file->id));

        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            imageFileIds: [$file->id],
        );

        self::assertTrue($repository->isAttachedToAsset($file->id));
        self::assertTrue($repository->isReferenced($file->id));

        $this->bed->run(fn () => $this->bed->assetImageLink()->replace($asset->id, []));

        self::assertFalse($repository->isAttachedToAsset($file->id));
        self::assertFalse($repository->isReferenced($file->id));
    }

    public function testPromoteOnlyPromotesActiveTemporaryFiles(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $active = $this->bed->uploadTmpImage($accountId, $user->getId());
        $deleted = $this->bed->uploadTmpImage($accountId, $user->getId());
        $repository = $this->bed->fileRepository();

        $this->bed->run(function () use ($repository, $active, $deleted): void {
            $repository->delete($deleted);
            $repository->promoteToPermanentByIds([$active->id, $deleted->id]);
        });
        $this->bed->clear();

        self::assertSame(FileStatusEnum::Permanent, $repository->findById($active->id)?->status);
        self::assertNull($repository->findById($deleted->id));
    }

    public function testIsReferencedIgnoresSoftDeletedUserAvatar(): void
    {
        $user = $this->bed->seedDefaultUser();
        $file = $this->bed->uploadGlobalTmpImage($user->getId());
        $userRepository = $this->bed->userRepository();
        $repository = $this->bed->fileRepository();

        $withAvatar = $user->withProfile(
            fname: $user->getFname(),
            lname: $user->getLname(),
            email: $user->getEmail(),
            passwordHash: $user->getPasswordHash(),
            city: $user->getCity(),
            avatarFileId: $file->id,
            phone: $user->getPhone(),
        );
        $this->bed->run(fn () => $userRepository->update($withAvatar));

        self::assertTrue($repository->isReferenced($file->id));

        $this->bed->run(fn () => $userRepository->delete($withAvatar));

        self::assertFalse($repository->isReferenced($file->id));
    }
}

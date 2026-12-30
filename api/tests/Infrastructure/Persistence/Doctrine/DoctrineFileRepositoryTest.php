<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Persistence\Doctrine;

use App\Application\Model\File\FileModel;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\DatabaseRawSqlTrait;

final class DoctrineFileRepositoryTest extends DatabaseTestCase
{
    use DatabaseRawSqlTrait;

    public function testSoftDeletedFileIsHiddenFromLookup(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $repository = $this->bed->fileRepository();

        $this->bed->run(fn () => $repository->delete($file));
        $this->bed->clear();

        self::assertNull($repository->findById($file->id));
    }

    public function testListByIdsReturnsOnlyActiveFiles(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $activeFile = $this->bed->uploadTmpImage($accountId, $user->getId());
        $deletedFile = $this->bed->uploadTmpImage($accountId, $user->getId());
        $repository = $this->bed->fileRepository();

        $this->bed->run(fn () => $repository->delete($deletedFile));
        $this->bed->clear();

        $files = $repository->listByIds([$activeFile->id, $deletedFile->id]);

        self::assertSame([$activeFile->id], array_map(static fn (FileModel $file): string => $file->id, $files));
    }

    public function testDeleteByIdsReturningStorageKeysSkipsSoftDeletedFiles(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $activeFile = $this->bed->uploadTmpImage($accountId, $user->getId());
        $deletedFile = $this->bed->uploadTmpImage($accountId, $user->getId());
        $repository = $this->bed->fileRepository();

        $this->bed->run(fn () => $repository->delete($deletedFile));
        $this->bed->clear();

        $storageKeys = $this->bed->run(
            fn (): array => $repository->deleteByIdsReturningStorageKeys([$activeFile->id, $deletedFile->id]),
        );

        self::assertSame([$activeFile->storageKey], $storageKeys);
        $this->bed->clear();
        self::assertNull($repository->findById($activeFile->id));
        self::assertSame(1, $this->rawCount(
            'SELECT COUNT(*) FROM files WHERE id = CAST(:id AS uuid)',
            ['id' => $deletedFile->id],
        ));
    }

    public function testIsReferencedReflectsAssetLinks(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $repository = $this->bed->fileRepository();

        self::assertFalse($repository->isReferenced($file->id));

        $asset = $this->bed->createAsset(
            accountId: $accountId,
            ownerId: $user->getId(),
            imageFileIds: [$file->id],
        );

        self::assertTrue($repository->isReferenced($file->id));

        $this->bed->run(fn () => $this->bed->assetImageLink()->replaceFiles($asset->id, []));

        self::assertFalse($repository->isReferenced($file->id));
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

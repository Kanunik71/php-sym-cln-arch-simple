<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\File\Action;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Enum\File\FileStatusEnum;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Service\File\Lifecycle\FileLifecycleService;
use App\Application\UseCase\Asset\Action\AssetCreateUseCase;
use App\Application\UseCase\File\Action\FileCleanupTmpUseCase;
use App\Application\ValueObject\Common\MoneyVo;
use App\Tests\DatabaseTestCase;

final class FileCleanupTmpUseCaseTest extends DatabaseTestCase
{
    public function testDeletesExpiredTemporaryFilesAndQueuesPurge(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $first = $this->bed->uploadTmpImage($accountId, $user->getId());
        $second = $this->bed->uploadTmpImage($accountId, $user->getId());
        $fresh = $this->bed->uploadTmpImage($accountId, $user->getId());

        $this->bed->expireFiles([$first->id, $second->id]);

        $deletedCount = $this->bed->get(FileCleanupTmpUseCase::class)->execute();

        self::assertSame(2, $deletedCount);

        $this->bed->clear();
        self::assertNull($this->bed->findFileById($first->id));
        self::assertNull($this->bed->findFileById($second->id));
        self::assertNotNull($this->bed->findFileById($fresh->id));

        $storage = $this->bed->get(FileStorageInterface::class);
        self::assertTrue($storage->exists(FileModel::storageKey($first->id)));

        $this->bed->relayOutbox();

        self::assertFalse($storage->exists(FileModel::storageKey($first->id)));
        self::assertFalse($storage->exists(FileModel::storageKey($second->id)));
        self::assertTrue($storage->exists(FileModel::storageKey($fresh->id)));
    }

    public function testDeletesInBatchesByConfiguredBatchSize(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $files = [
            $this->bed->uploadTmpImage($accountId, $user->getId()),
            $this->bed->uploadTmpImage($accountId, $user->getId()),
            $this->bed->uploadTmpImage($accountId, $user->getId()),
        ];

        $this->bed->expireFiles(array_map(static fn (FileModel $file): string => $file->id, $files));

        $cleanup = new FileCleanupTmpUseCase(
            $this->bed->get(FileLifecycleService::class),
            $this->bed->get(TransactionManagerInterface::class),
            tmpTtlHours: 24,
            batchSize: 2,
            batchJitterMs: 0,
        );

        self::assertSame(3, $cleanup->execute());

        $this->bed->clear();
        foreach ($files as $file) {
            self::assertNull($this->bed->findFileById($file->id));
        }
    }

    public function testKeepsPermanentFileEvenWhenOlderThanTtl(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());

        $this->bed->get(AssetCreateUseCase::class)->execute(
            new AssetCreateModel(
                name: 'Laptop',
                price: new MoneyVo(999.99),
                type: AssetTypeEnum::Physical,
                imageFileIds: [$file->id],
            ),
            userId: $user->getId(),
            accountId: $accountId,
        );

        $this->bed->expireFiles([$file->id]);

        $deletedCount = $this->bed->get(FileCleanupTmpUseCase::class)->execute();
        self::assertSame(0, $deletedCount);

        $this->bed->clear();
        $persisted = $this->bed->findFileById($file->id);
        self::assertNotNull($persisted);
        self::assertSame(FileStatusEnum::Permanent, $persisted->status);

        $this->bed->relayOutbox();
        self::assertTrue($this->bed->get(FileStorageInterface::class)->exists(FileModel::storageKey($file->id)));
    }

    public function testKeepsSoftDeletedTemporaryFile(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $file = $this->bed->uploadTmpImage($accountId, $user->getId());
        $this->bed->run(fn () => $this->bed->fileRepository()->delete($file));
        $this->bed->expireFiles([$file->id]);

        $deletedCount = $this->bed->get(FileCleanupTmpUseCase::class)->execute();

        self::assertSame(0, $deletedCount);
        self::assertNull($this->bed->findFileById($file->id));
        self::assertTrue($this->bed->get(FileStorageInterface::class)->exists(FileModel::storageKey($file->id)));
    }
}

<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\File\Action;

use App\Application\Enum\Asset\AssetTypeEnum;
use App\Application\Model\Asset\Action\AssetCreateModel;
use App\Application\Model\File\Action\FileUploadInitModel;
use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileStorageInterface;
use App\Application\UseCase\Asset\Action\AssetCreateUseCase;
use App\Application\UseCase\File\Action\FileCleanupUploadsUseCase;
use App\Application\UseCase\File\Action\FileUploadInitUseCase;
use App\Application\ValueObject\Common\MoneyVo;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\TestBed;
use App\Tests\Support\Trait\Common\DatabaseRawSqlTrait;

final class FileCleanupUploadsUseCaseTest extends DatabaseTestCase
{
    use DatabaseRawSqlTrait;

    public function testDeletesExpiredSessionAndPurgesStagingObject(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $bytes = TestBed::minimalJpeg();
        $ticket = $this->bed->get(FileUploadInitUseCase::class)->execute(
            new FileUploadInitModel('photo.jpg', strlen($bytes), 'image/jpeg'),
            userId: $user->getId(),
            accountId: $accountId,
        );
        $storage = $this->bed->get(FileStorageInterface::class);
        $storage->write($ticket->key, $bytes);
        $this->bed->expireUpload($ticket->uploadId);

        $deleted = $this->bed->get(FileCleanupUploadsUseCase::class)->execute();

        self::assertSame(1, $deleted);
        self::assertNull($this->bed->fileUploadRepository()->findById($ticket->uploadId));
        self::assertTrue($storage->exists($ticket->key));

        $this->bed->relayOutbox();

        self::assertFalse($storage->exists($ticket->key));
        self::assertFalse($storage->exists(FileModel::storageKey($ticket->uploadId)));
    }

    public function testDeletesExpiredCompletedUploadCandidateAndPurgesStorage(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $candidate = $this->bed->createCompletedUploadCandidate($accountId, $user->getId());
        $store = $this->bed->get(FileStorageInterface::class);
        $this->bed->expireCompletedUpload($candidate->id);

        $deleted = $this->bed->get(FileCleanupUploadsUseCase::class)->execute();

        self::assertSame(1, $deleted);
        self::assertNull($this->bed->fileUploadRepository()->findById($candidate->id));
        $this->bed->clear();
        self::assertNull($this->bed->findFileById($candidate->id));

        $this->bed->relayOutbox();
        self::assertFalse($store->exists(FileModel::storageKey($candidate->id)));
    }

    public function testKeepsReferencedCompletedUploadFileOnExpiry(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $candidate = $this->bed->createCompletedUploadCandidate($accountId, $user->getId());

        $this->bed->get(AssetCreateUseCase::class)->execute(
            new AssetCreateModel(
                name: 'Laptop',
                price: new MoneyVo(999.99),
                type: AssetTypeEnum::Physical,
                imageFileIds: [$candidate->id],
            ),
            userId: $user->getId(),
            accountId: $accountId,
        );

        $this->bed->expireCompletedUpload($candidate->id);

        $deleted = $this->bed->get(FileCleanupUploadsUseCase::class)->execute();

        self::assertSame(1, $deleted);
        $this->bed->clear();
        self::assertNotNull($this->bed->findFileById($candidate->id));

        $this->bed->relayOutbox();
        self::assertTrue($this->bed->get(FileStorageInterface::class)->exists(FileModel::storageKey($candidate->id)));
    }

    public function testDeletesExpiredCompletedSessionOfSoftDeletedCandidateWithoutPurge(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $candidate = $this->bed->createCompletedUploadCandidate($accountId, $user->getId());
        $this->bed->run(fn () => $this->bed->fileRepository()->delete($candidate));
        $this->bed->expireCompletedUpload($candidate->id);

        $deleted = $this->bed->get(FileCleanupUploadsUseCase::class)->execute();

        self::assertSame(1, $deleted);
        self::assertNull($this->bed->fileUploadRepository()->findById($candidate->id));
        self::assertSame(1, $this->rawCount(
            'SELECT COUNT(*) FROM files WHERE id = CAST(:id AS uuid) AND deleted_at IS NOT NULL',
            ['id' => $candidate->id],
        ));
        self::assertSame(0, $this->bed->outboxRowsCount());

        $this->bed->relayOutbox();
        self::assertTrue($this->bed->get(FileStorageInterface::class)->exists(FileModel::storageKey($candidate->id)));
    }

    public function testDeletesExpiredCompletedSessionWhenFileRowIsMissing(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $candidate = $this->bed->createCompletedUploadCandidate($accountId, $user->getId());
        $this->bed->run(
            fn (): array => $this->bed->fileRepository()->deleteByIdsReturningStorageKeys([$candidate->id]),
        );
        $this->bed->expireCompletedUpload($candidate->id);

        $deleted = $this->bed->get(FileCleanupUploadsUseCase::class)->execute();

        self::assertSame(1, $deleted);
        self::assertNull($this->bed->fileUploadRepository()->findById($candidate->id));
        self::assertSame(0, $this->bed->outboxRowsCount());

        $this->bed->relayOutbox();
        self::assertTrue($this->bed->get(FileStorageInterface::class)->exists(FileModel::storageKey($candidate->id)));
    }

    public function testKeepsActiveSession(): void
    {
        $user = $this->bed->seedDefaultUser();
        $accountId = $this->bed->createAccountFor($user->getId());
        $bytes = TestBed::minimalJpeg();
        $ticket = $this->bed->get(FileUploadInitUseCase::class)->execute(
            new FileUploadInitModel('photo.jpg', strlen($bytes), 'image/jpeg'),
            userId: $user->getId(),
            accountId: $accountId,
        );

        $deleted = $this->bed->get(FileCleanupUploadsUseCase::class)->execute();

        self::assertSame(0, $deleted);
        self::assertNotNull($this->bed->fileUploadRepository()->findById($ticket->uploadId));
        self::assertSame(0, $this->bed->outboxRowsCount());
    }
}

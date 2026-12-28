<?php

declare(strict_types=1);

namespace App\Application\Service\File\Lifecycle;

use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileRepositoryInterface;
use DateTimeImmutable;

final readonly class FileLifecycleService
{
    public function __construct(
        private FileRepositoryInterface $fileRepository,
        private StoragePurgeService $storagePurgeService,
    ) {
    }

    /**
     * Promotes locked temporary files to permanent. Idempotent: files that are
     * already permanent (for example promoted by a concurrent request) are kept as is.
     *
     * @param list<string> $fileIds
     */
    public function promote(array $fileIds): void
    {
        $this->fileRepository->promoteToPermanentByIds($fileIds);
    }

    /**
     * Soft-deletes a locked file row when no aggregate still references the file.
     * The storage object is kept until app:data:cleanup-deleted purges it after retention.
     */
    public function deleteUnreferenced(FileModel $file): void
    {
        if ($this->fileRepository->isReferenced($file->id)) {
            return;
        }

        $this->fileRepository->delete($file);
    }

    /**
     * Hard-deletes the file rows in one statement and queues their storage purges
     * in the outbox; must be called inside the transaction (retention physical purge).
     *
     * @param list<string> $fileIds
     *
     * @return int number of deleted rows
     */
    public function deleteBatch(array $fileIds): int
    {
        if ($fileIds === []) {
            return 0;
        }

        $storageKeys = $this->fileRepository->deleteByIdsReturningStorageKeys($fileIds);
        $this->storagePurgeService->queueStoragePurge($storageKeys);

        return count($storageKeys);
    }

    /**
     * Deletes one batch of expired Temporary files and records storage purges
     * in the outbox. Must be called inside the current transaction.
     */
    public function deleteExpiredTemporaryBatch(DateTimeImmutable $updatedBefore, int $limit): int
    {
        $storageKeys = $this->fileRepository->deleteExpiredTemporaryBatch($updatedBefore, $limit);
        $this->storagePurgeService->queueStoragePurge($storageKeys);

        return count($storageKeys);
    }
}

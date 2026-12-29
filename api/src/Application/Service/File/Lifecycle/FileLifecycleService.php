<?php

declare(strict_types=1);

namespace App\Application\Service\File\Lifecycle;

use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileRepositoryInterface;

final readonly class FileLifecycleService
{
    public function __construct(
        private FileRepositoryInterface $fileRepository,
        private StoragePurgeService $storagePurgeService,
    ) {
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
     * Hard-deletes active candidate files that no aggregate references anymore
     * and queues their storage purges in the outbox; must be called inside the
     * transaction (unattached upload candidates cleanup).
     *
     * @param list<FileModel> $files
     *
     * @return int number of deleted rows
     */
    public function deleteUnreferencedCandidates(array $files): int
    {
        $fileIds = [];

        foreach ($files as $file) {
            if (!$this->fileRepository->isReferenced($file->id)) {
                $fileIds[] = $file->id;
            }
        }

        return $this->deleteBatch($fileIds);
    }

    /**
     * Hard-deletes the active file rows in one statement and queues their storage
     * purges in the outbox; soft-deleted rows are left to retention cleanup.
     * Must be called inside the transaction.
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
}

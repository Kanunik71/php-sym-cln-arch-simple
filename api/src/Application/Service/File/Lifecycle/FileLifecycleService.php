<?php

declare(strict_types=1);

namespace App\Application\Service\File\Lifecycle;

use App\Application\Model\File\FileModel;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\Outbox\OutboxRepositoryInterface;
use DateTimeImmutable;

final readonly class FileLifecycleService
{
    public function __construct(
        private FileRepositoryInterface $fileRepository,
        private OutboxRepositoryInterface $outbox,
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
     * Deletes a locked file row and queues the storage purge when no aggregate
     * still references the file.
     */
    public function deleteUnreferenced(FileModel $file): void
    {
        if ($this->fileRepository->isReferenced($file->id)) {
            return;
        }

        $this->fileRepository->delete($file);
        $this->outbox->addStoragePurge($file->storageKey);
    }

    /**
     * Deletes a locked file row and queues its storage purge unconditionally
     * (used when the whole owner is being purged).
     */
    public function deleteRecords(FileModel $file): void
    {
        $this->fileRepository->delete($file);
        $this->outbox->addStoragePurge($file->storageKey);
    }

    /**
     * Deletes one batch of expired Temporary files and records storage purges
     * in the outbox. Must be called inside the current transaction.
     */
    public function deleteExpiredTemporaryBatch(DateTimeImmutable $updatedBefore, int $limit): int
    {
        $storageKeys = $this->fileRepository->deleteExpiredTemporaryBatch($updatedBefore, $limit);

        foreach ($storageKeys as $storageKey) {
            $this->outbox->addStoragePurge($storageKey);
        }

        return count($storageKeys);
    }
}

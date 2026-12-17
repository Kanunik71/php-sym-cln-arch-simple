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
     * @param array<string, FileModel> $files
     */
    public function promote(array $files): void
    {
        foreach ($files as $file) {
            if (!$file->isTemporary()) {
                continue;
            }

            $this->fileRepository->save($file->promotedToPermanent());
        }
    }

    /**
     * Deletes file DB rows and records storage purges; files still referenced
     * by another aggregate are kept.
     *
     * @param list<string> $fileIds
     */
    public function deleteRecords(
        array $fileIds,
        ?string $excludeAssetId = null,
        ?string $excludeOwnerId = null,
        ?string $excludeUserId = null,
    ): void {
        if ($fileIds === []) {
            return;
        }

        $filesById = $this->lockFiles($fileIds);

        foreach ($fileIds as $fileId) {
            $file = $filesById[$fileId] ?? null;
            if ($file === null) {
                continue;
            }

            if ($this->fileRepository->isReferenced($fileId, $excludeAssetId, $excludeOwnerId, $excludeUserId)) {
                continue;
            }

            $this->deleteFile($file);
        }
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

    /**
     * @param list<string> $fileIds
     *
     * @return array<string, FileModel>
     */
    private function lockFiles(array $fileIds): array
    {
        if ($fileIds === []) {
            return [];
        }

        return $this->fileRepository->lockForUpdateByIds($fileIds);
    }

    private function deleteFile(FileModel $file): void
    {
        $this->fileRepository->delete($file);
        $this->outbox->addStoragePurge($file->storageKey);
    }
}

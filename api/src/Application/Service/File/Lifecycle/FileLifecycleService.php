<?php

declare(strict_types=1);

namespace App\Application\Service\File\Lifecycle;

use App\Application\Exception\File\FileNotFoundException;
use App\Application\Model\File\FileModel;
use App\Application\Policy\File\AttachFilePolicy;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\Outbox\OutboxRepositoryInterface;
use DateTimeImmutable;

final readonly class FileLifecycleService
{
    public function __construct(
        private AttachFilePolicy $attachFilePolicy,
        private FileRepositoryInterface $fileRepository,
        private OutboxRepositoryInterface $outbox,
    ) {
    }

    /**
     * Locks and promotes files referenced by the payload: an unknown id is a
     * broken payload (400); ownership is enforced for every file. Must be
     * called inside the write transaction.
     *
     * @param list<string> $fileIds
     */
    public function promoteAttachedFiles(array $fileIds, string $ownerUserId): void
    {
        if ($fileIds === []) {
            return;
        }

        $filesById = $this->lockFiles($fileIds);

        foreach ($fileIds as $fileId) {
            $file = $filesById[$fileId] ?? throw FileNotFoundException::forPayload($fileId);
            $this->attachFilePolicy->assertCanAttach($file, $ownerUserId);
        }

        foreach ($fileIds as $fileId) {
            $this->promote($filesById[$fileId]);
        }
    }

    /**
     * Updates the DB rows inside the current transaction; locks the union of
     * affected files up front, promotes added files and deletes removed files
     * that are no longer referenced by another aggregate.
     *
     * @param list<string> $oldFileIds
     * @param list<string> $newFileIds
     */
    public function syncFileIds(
        array $oldFileIds,
        array $newFileIds,
        string $ownerUserId,
        ?string $excludeAssetId = null,
        ?string $excludeUserId = null,
    ): void {
        $toRemove = array_values(array_diff($oldFileIds, $newFileIds));
        $toAdd = array_values(array_diff($newFileIds, $oldFileIds));

        if ($toAdd === [] && $toRemove === []) {
            return;
        }

        $filesById = $this->lockFiles([...$toAdd, ...$toRemove]);

        foreach ($toAdd as $fileId) {
            $file = $filesById[$fileId] ?? throw FileNotFoundException::forPayload($fileId);
            $this->attachFilePolicy->assertCanAttach($file, $ownerUserId);
            $this->promote($file);
        }

        foreach ($toRemove as $fileId) {
            $file = $filesById[$fileId] ?? null;
            if ($file === null) {
                continue;
            }

            if ($this->fileRepository->isReferenced($fileId, $excludeAssetId, null, $excludeUserId)) {
                continue;
            }

            $this->deleteFile($file);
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

    private function promote(FileModel $file): void
    {
        if (!$file->isTemporary()) {
            return;
        }

        $this->fileRepository->save($file->promotedToPermanent());
    }

    private function deleteFile(FileModel $file): void
    {
        $this->fileRepository->delete($file);
        $this->outbox->addStoragePurge($file->storageKey);
    }
}

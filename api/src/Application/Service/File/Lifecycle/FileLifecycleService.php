<?php

declare(strict_types=1);

namespace App\Application\Service\File\Lifecycle;

use App\Application\Exception\File\FileNotFoundException;
use App\Application\Model\File\FileModel;
use App\Application\Policy\File\AttachFilePolicy;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\Outbox\OutboxRepositoryInterface;

final readonly class FileLifecycleService
{
    public function __construct(
        private AttachFilePolicy $attachFilePolicy,
        private FileRepositoryInterface $fileRepository,
        private OutboxRepositoryInterface $outbox,
    ) {
    }

    /**
     * Promotes files inside the current DB transaction; the storage object is
     * immutable, so no storage work is needed.
     *
     * @param list<string> $fileIds
     */
    public function attachFiles(array $fileIds, string $ownerUserId): void
    {
        foreach ($fileIds as $fileId) {
            $this->promoteById($fileId, $ownerUserId);
        }
    }

    /**
     * Updates the DB rows inside the current transaction; storage work is
     * recorded in the outbox.
     *
     * @param list<string> $oldFileIds
     * @param list<string> $newFileIds
     */
    public function syncFileIds(array $oldFileIds, array $newFileIds, string $ownerUserId): void
    {
        $toRemove = array_values(array_diff($oldFileIds, $newFileIds));
        $toAdd = array_values(array_diff($newFileIds, $oldFileIds));

        $this->attachFiles($toAdd, $ownerUserId);

        foreach ($toRemove as $fileId) {
            $this->deleteRecords([$fileId]);
        }
    }

    /**
     * Payload file references must exist before they reach persistence: an unknown
     * id is a broken payload (400), not an FK violation (500). Ownership is
     * enforced later, when the file is actually attached.
     *
     * @param list<string> $fileIds
     */
    public function assertFilesExist(array $fileIds): void
    {
        foreach ($fileIds as $fileId) {
            $this->requireFile($fileId);
        }
    }

    /**
     * Promotes a file referenced by the request payload: an unknown id is a broken
     * payload (400), unlike a file addressed by the route (404).
     *
     * The row becomes permanent inside the current transaction; the storage
     * object stays at its immutable key.
     */
    public function promoteById(string $fileId, string $ownerUserId): void
    {
        $file = $this->requireFile($fileId);

        $this->attachFilePolicy->assertCanAttach($file, $ownerUserId);

        $this->promote($file);
    }

    private function requireFile(string $fileId): FileModel
    {
        return $this->fileRepository->findById($fileId) ?? throw FileNotFoundException::forPayload($fileId);
    }

    public function delete(FileModel $file): void
    {
        $this->deleteRecords([$file->id]);
    }

    /**
     * Deletes file DB rows and records storage purges in the outbox.
     *
     * @param list<string> $fileIds
     */
    public function deleteRecords(array $fileIds): void
    {
        foreach ($fileIds as $fileId) {
            $file = $this->fileRepository->findById($fileId);
            if ($file === null) {
                continue;
            }

            $this->fileRepository->delete($file);
            $this->outbox->addStoragePurge($file->storageKey);
        }
    }

    private function promote(FileModel $file): void
    {
        if (!$file->isTemporary()) {
            return;
        }

        $this->fileRepository->save($file->promotedToPermanent());
    }
}

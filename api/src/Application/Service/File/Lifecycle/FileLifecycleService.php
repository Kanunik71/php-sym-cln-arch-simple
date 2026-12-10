<?php

declare(strict_types=1);

namespace App\Application\Service\File\Lifecycle;

use App\Application\Exception\File\FileNotFoundException;
use App\Application\Model\File\FileModel;
use App\Application\Model\File\FileStorageChangesModel;
use App\Application\Model\File\FileStorageMoveModel;
use App\Application\Policy\File\AttachFilePolicy;
use App\Application\Port\File\FileRepositoryInterface;
use App\Application\Port\File\FileStorageInterface;

final readonly class FileLifecycleService
{
    public function __construct(
        private AttachFilePolicy $attachFilePolicy,
        private FileRepositoryInterface $fileRepository,
        private FileStorageInterface $fileStorage,
    ) {
    }

    /**
     * Promotes files inside the current DB transaction; returns the object-storage
     * moves the caller performs after commit.
     *
     * @param list<string> $fileIds
     *
     * @return list<FileStorageMoveModel>
     */
    public function attachFiles(array $fileIds, string $ownerUserId): array
    {
        $moves = [];

        foreach ($fileIds as $fileId) {
            $move = $this->promoteById($fileId, $ownerUserId);

            if ($move !== null) {
                $moves[] = $move;
            }
        }

        return $moves;
    }

    /**
     * Updates the DB rows inside the current transaction; returns pending storage work.
     *
     * @param list<string> $oldFileIds
     * @param list<string> $newFileIds
     */
    public function syncFileIds(array $oldFileIds, array $newFileIds, string $ownerUserId): FileStorageChangesModel
    {
        $toRemove = array_values(array_diff($oldFileIds, $newFileIds));
        $toAdd = array_values(array_diff($newFileIds, $oldFileIds));

        $moves = $this->attachFiles($toAdd, $ownerUserId);

        $deletions = [];

        foreach ($toRemove as $fileId) {
            $deletions = [...$deletions, ...$this->deleteRecords([$fileId])];
        }

        return new FileStorageChangesModel(moves: $moves, deletions: $deletions);
    }

    /** Applies pending storage work after the DB transaction commits. */
    public function applyChanges(FileStorageChangesModel $changes): void
    {
        foreach ($changes->moves as $move) {
            $this->fileStorage->move($move->fromKey, $move->toKey);
        }

        $this->purgeStorage($changes->deletions);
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
     * The row becomes permanent inside the current transaction; the actual storage
     * move is returned and must run after commit.
     */
    public function promoteById(string $fileId, string $ownerUserId): ?FileStorageMoveModel
    {
        $file = $this->requireFile($fileId);

        $this->attachFilePolicy->assertCanAttach($file, $ownerUserId);

        return $this->promote($file);
    }

    private function requireFile(string $fileId): FileModel
    {
        return $this->fileRepository->findById($fileId) ?? throw FileNotFoundException::forPayload($fileId);
    }

    public function deleteById(string $fileId): void
    {
        $file = $this->fileRepository->findById($fileId);
        if ($file !== null) {
            $this->delete($file);
        }
    }

    public function delete(FileModel $file): void
    {
        $this->purgeStorage($this->deleteRecords([$file->id]));
    }

    /**
     * Deletes file DB rows. Returns storage keys to purge after the surrounding DB transaction commits.
     *
     * @param list<string> $fileIds
     *
     * @return list<string>
     */
    public function deleteRecords(array $fileIds): array
    {
        $storageKeys = [];

        foreach ($fileIds as $fileId) {
            $file = $this->fileRepository->findById($fileId);
            if ($file === null) {
                continue;
            }

            $storageKeys[] = $file->storageKey;
            $this->fileRepository->delete($file);
        }

        return $storageKeys;
    }

    /** @param list<string> $storageKeys */
    public function purgeStorage(array $storageKeys): void
    {
        foreach ($storageKeys as $key) {
            $this->fileStorage->delete($key);
        }
    }

    private function promote(FileModel $file): ?FileStorageMoveModel
    {
        if (!$file->isTemporary()) {
            return null;
        }

        $fromKey = $file->storageKey;
        $promoted = $file->promotedToPermanent();
        $this->fileRepository->save($promoted);

        return new FileStorageMoveModel(fromKey: $fromKey, toKey: $promoted->storageKey);
    }
}

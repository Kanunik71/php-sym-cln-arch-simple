<?php

declare(strict_types=1);

namespace App\Application\Port\File;

use App\Application\Model\File\FileModel;

interface FileRepositoryInterface
{
    public function save(FileModel $file): FileModel;

    public function update(FileModel $file): FileModel;

    /**
     * Finds an active file by id.
     */
    public function findById(string $id): ?FileModel;

    /**
     * Finds active files by ids.
     *
     * @param list<string> $ids
     *
     * @return list<FileModel>
     */
    public function listByIds(array $ids): array;

    public function isReferenced(string $fileId): bool;

    /**
     * Hard-deletes the given active rows in one statement and returns the storage
     * keys of the rows actually deleted; soft-deleted rows are skipped and left
     * to retention cleanup.
     *
     * @param list<string> $fileIds
     *
     * @return list<string>
     */
    public function deleteByIdsReturningStorageKeys(array $fileIds): array;

    /**
     * Soft-deletes an active file row.
     */
    public function delete(FileModel $file): void;
}

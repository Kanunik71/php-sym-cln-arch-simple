<?php

declare(strict_types=1);

namespace App\Application\Port\File;

use App\Application\Model\File\FileModel;
use DateTimeImmutable;

interface FileRepositoryInterface
{
    public function save(FileModel $file): FileModel;

    public function update(FileModel $file): FileModel;

    /**
     * Finds an active file by id regardless of its scope (account or global).
     */
    public function findById(string $id): ?FileModel;

    /**
     * Promotes the given active files from Temporary to Permanent in one conditional UPDATE.
     *
     * @param list<string> $fileIds
     */
    public function promoteToPermanentByIds(array $fileIds): void;

    /**
     * Atomically deletes one batch of expired active Temporary files.
     *
     * @return list<string> storage keys of the deleted rows
     */
    public function deleteExpiredTemporaryBatch(DateTimeImmutable $updatedBefore, int $limit): array;

    public function isReferenced(string $fileId): bool;

    public function isAttachedToAsset(string $fileId): bool;

    /**
     * Hard-deletes the given rows in one statement and returns the storage keys
     * of the rows actually deleted.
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

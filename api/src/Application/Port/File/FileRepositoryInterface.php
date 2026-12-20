<?php

declare(strict_types=1);

namespace App\Application\Port\File;

use App\Application\Model\File\FileModel;
use DateTimeImmutable;

interface FileRepositoryInterface
{
    public function save(FileModel $file): FileModel;

    public function findById(string $id): ?FileModel;

    /**
     * @param list<string> $ids
     *
     * @return list<FileModel>
     */
    public function listByIds(array $ids): array;

    /**
     * Pessimistic row lock FOR UPDATE inside the current transaction: the file
     * is about to be modified/deleted. Conflicting writers wait until
     * commit/rollback. Ids are deduplicated and locked in id order to prevent
     * deadlocks. Missing ids are absent from the result map.
     *
     * @param list<string> $ids
     *
     * @return array<string, FileModel> map keyed by file id
     */
    public function lockForUpdateByIds(array $ids): array;

    /**
     * Pessimistic key-share row lock FOR KEY SHARE inside the current
     * transaction: the file is only referenced; ordinary updates are not
     * blocked, but delete/PK update waits. Missing ids are absent from the
     * result map.
     *
     * @param list<string> $ids
     *
     * @return array<string, FileModel> map keyed by file id
     */
    public function lockForKeyShareByIds(array $ids): array;

    /**
     * Promotes the given files from Temporary to Permanent in one conditional
     * UPDATE (no read/persist): idempotent, a missing or already permanent row
     * is a no-op and never resurrects a deleted file.
     *
     * @param list<string> $fileIds
     */
    public function promoteToPermanentByIds(array $fileIds): void;

    /**
     * Atomically deletes one batch of expired Temporary files; rows that became
     * Permanent or were deleted concurrently are re-checked by the DELETE predicate.
     *
     * @return list<string> storage keys of the deleted rows
     */
    public function deleteExpiredTemporaryBatch(DateTimeImmutable $updatedBefore, int $limit): array;

    /**
     * Whether any aggregate still references the file.
     */
    public function isReferenced(string $fileId): bool;

    /**
     * Deletes the given rows in one statement per chunk and returns the storage
     * keys of the rows actually deleted.
     *
     * @param list<string> $fileIds
     *
     * @return list<string>
     */
    public function deleteByIdsReturningStorageKeys(array $fileIds): array;

    /** @return list<FileModel> */
    public function listByOwnerId(string $ownerId): array;

    /**
     * Keyset batch of files owned by the user, ordered by id ascending.
     *
     * @return list<FileModel>
     */
    public function listByOwnerIdBatch(string $ownerId, string $cursor, int $limit): array;

    public function delete(FileModel $file): void;
}

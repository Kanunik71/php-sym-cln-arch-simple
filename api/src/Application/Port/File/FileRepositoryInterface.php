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
     * Atomically deletes one batch of expired Temporary files; rows that became
     * Permanent or were deleted concurrently are re-checked by the DELETE predicate.
     *
     * @return list<string> storage keys of the deleted rows
     */
    public function deleteExpiredTemporaryBatch(DateTimeImmutable $updatedBefore, int $limit): array;

    /**
     * Whether any aggregate still references the file, ignoring the given
     * aggregates that are being modified/deleted in the current transaction.
     */
    public function isReferenced(
        string $fileId,
        ?string $excludeAssetId = null,
        ?string $excludeOwnerId = null,
        ?string $excludeUserId = null,
    ): bool;

    /** @return list<FileModel> */
    public function listByOwnerId(string $ownerId): array;

    public function delete(FileModel $file): void;
}

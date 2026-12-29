<?php

declare(strict_types=1);

namespace App\Application\Port\File;

use App\Application\Model\File\FileUploadCleanupItemModel;
use App\Application\Model\File\FileUploadModel;
use DateTimeImmutable;

interface FileUploadRepositoryInterface
{
    public function save(FileUploadModel $upload): FileUploadModel;

    public function findById(string $id): ?FileUploadModel;

    /**
     * Deletes one batch of expired/stale upload sessions in a single statement
     * (`FOR UPDATE SKIP LOCKED`) and returns them for storage-purge decisions.
     *
     * @return list<FileUploadCleanupItemModel>
     */
    public function deleteExpiredBatch(
        DateTimeImmutable $now,
        DateTimeImmutable $staleBefore,
        DateTimeImmutable $completedBefore,
        int $limit,
    ): array;

    /**
     * Hard-deletes all non-Completed upload sessions of an account; Completed
     * sessions stay upload candidates until TTL/retention cleanup.
     *
     * @return list<FileUploadCleanupItemModel>
     */
    public function deleteByAccountId(string $accountId): array;

    /**
     * Hard-deletes non-Completed upload sessions of a user in an account.
     *
     * @return list<FileUploadCleanupItemModel>
     */
    public function deleteByOwnerIdAndAccount(string $ownerId, string $accountId): array;

    /**
     * Hard-deletes all non-Completed upload sessions of a user.
     *
     * @return list<FileUploadCleanupItemModel>
     */
    public function deleteByOwnerId(string $ownerId): array;
}

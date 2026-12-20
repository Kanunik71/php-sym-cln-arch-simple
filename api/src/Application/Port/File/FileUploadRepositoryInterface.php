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
     * Pessimistic row lock FOR UPDATE inside the current transaction.
     *
     * @param list<string> $ids
     *
     * @return array<string, FileUploadModel> map keyed by upload id
     */
    public function lockForUpdateByIds(array $ids): array;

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
}

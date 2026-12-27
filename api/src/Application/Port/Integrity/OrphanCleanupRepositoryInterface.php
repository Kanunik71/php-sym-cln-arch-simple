<?php

declare(strict_types=1);

namespace App\Application\Port\Integrity;

use App\Application\Model\File\FileUploadCleanupItemModel;

/**
 * Batched raw lookups/repairs of rows whose referenced parent row is missing.
 * Used only by the orphan reconciliation job: manual deletes must not rely on
 * this port.
 */
interface OrphanCleanupRepositoryInterface
{
    /**
     * Keyset batch of distinct owner/user ids referenced by aggregates and
     * absent from the users table.
     *
     * @return list<string>
     */
    public function listMissingOwnerIdsBatch(string $cursor, int $limit): array;

    public function deleteOrphanedAssetTaskBatch(int $limit): int;

    public function deleteOrphanedTaskUsersBatch(int $limit): int;

    /**
     * @return list<string> file_id per deleted asset_file row (duplicates preserved)
     */
    public function deleteOrphanedAssetFilesBatch(int $limit): array;

    /**
     * @return list<string> task_group_id per deleted task_group_task row (duplicates preserved)
     */
    public function deleteOrphanedTaskGroupTasksBatch(int $limit): array;

    public function clearOrphanedTaskParentsBatch(int $limit): int;

    public function clearOrphanedUserAvatarsBatch(int $limit): int;

    public function deleteOrphanedRefreshTokensBatch(int $limit): int;

    public function deleteOrphanedNotificationPreferencesBatch(int $limit): int;

    /**
     * @return list<FileUploadCleanupItemModel>
     */
    public function deleteOrphanedFileUploadsBatch(int $limit): array;
}

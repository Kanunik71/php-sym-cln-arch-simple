<?php

declare(strict_types=1);

namespace App\Application\Port\Retention;

use App\Application\Model\Retention\Read\RetentionPurgeResultModel;
use DateTimeImmutable;

/**
 * Physical purge of soft-deleted rows for the retention job.
 */
interface RetentionRepositoryInterface
{
    /** @return list<string> */
    public function listExpiredAccountIds(string $cursor, int $limit, DateTimeImmutable $deletedBefore): array;

    public function purgeAccount(string $accountId): RetentionPurgeResultModel;

    /** @return list<string> */
    public function listExpiredFileIds(string $cursor, int $limit, DateTimeImmutable $deletedBefore): array;

    /** @param list<string> $fileIds */
    public function purgeFiles(array $fileIds): RetentionPurgeResultModel;

    /** @return list<string> */
    public function listExpiredTaskIds(string $cursor, int $limit, DateTimeImmutable $deletedBefore): array;

    /** @param list<string> $taskIds */
    public function purgeTasks(array $taskIds): RetentionPurgeResultModel;

    /** @return list<string> */
    public function listExpiredTaskGroupIds(string $cursor, int $limit, DateTimeImmutable $deletedBefore): array;

    /** @param list<string> $taskGroupIds */
    public function purgeTaskGroups(array $taskGroupIds): RetentionPurgeResultModel;

    /** @return list<string> */
    public function listExpiredAssetIds(string $cursor, int $limit, DateTimeImmutable $deletedBefore): array;

    /** @param list<string> $assetIds */
    public function purgeAssets(array $assetIds): RetentionPurgeResultModel;

    /** @return list<string> */
    public function listExpiredUserIds(string $cursor, int $limit, DateTimeImmutable $deletedBefore): array;

    /** @param list<string> $userIds */
    public function purgeUsers(array $userIds): RetentionPurgeResultModel;
}

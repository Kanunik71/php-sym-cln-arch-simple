<?php

declare(strict_types=1);

namespace App\Application\Port\TaskGroup;

use App\Application\Model\TaskGroup\Read\TaskStatusCountsModel;
use App\Application\Model\TaskGroup\TaskGroupMembershipFactsModel;
use App\Application\Model\TaskGroup\TaskGroupModel;

interface TaskGroupRepositoryInterface
{
    public function save(TaskGroupModel $taskGroup): TaskGroupModel;

    public function findById(string $id, string $accountId): ?TaskGroupModel;

    /**
     * Batch of rows before the given cursor, ordered by id descending - for full-table scans.
     *
     * @return list<TaskGroupModel>
     */
    public function listBatchBefore(string $beforeId, string $accountId, int $limit): array;

    /** @return list<TaskGroupModel> */
    public function listByTaskId(string $taskId, string $accountId): array;

    /**
     * @param list<string> $taskGroupIds
     *
     * @return array<string, TaskStatusCountsModel>
     */
    public function listTaskStatusCountsByIds(array $taskGroupIds, string $accountId): array;

    /**
     * @param list<string> $ids
     *
     * @return list<TaskGroupModel>
     */
    public function listByIds(array $ids, string $accountId): array;

    /**
     * @param list<string> $taskGroupIds
     *
     * @return array<string, TaskGroupMembershipFactsModel>
     */
    public function listMembershipFactsByIds(array $taskGroupIds, string $accountId): array;

    public function delete(TaskGroupModel $taskGroup): void;

    /**
     * @param list<string> $taskGroupIds
     *
     * @return array<string, string> group id => account id
     */
    public function listAccountIdsByGroupIds(array $taskGroupIds): array;
}

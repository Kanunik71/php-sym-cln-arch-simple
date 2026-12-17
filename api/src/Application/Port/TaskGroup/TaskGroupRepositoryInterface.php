<?php

declare(strict_types=1);

namespace App\Application\Port\TaskGroup;

use App\Application\Model\TaskGroup\Read\TaskStatusCountsModel;
use App\Application\Model\TaskGroup\TaskGroupMembershipFactsModel;
use App\Application\Model\TaskGroup\TaskGroupModel;

/**
 * TaskGroup aggregate persistence.
 *
 * Task links are a separate association — see TaskGroupTaskLinkInterface.
 */
interface TaskGroupRepositoryInterface
{
    public function save(TaskGroupModel $taskGroup): TaskGroupModel;

    public function findById(string $id): ?TaskGroupModel;

    /**
     * Batch of rows before the given cursor, ordered by id descending — for full-table scans.
     *
     * The cursor is the id of the first row of the previous batch; the first
     * call passes the highest possible id. Keyset pagination keeps a full
     * traversal linear: each batch continues where the previous one stopped,
     * without re-reading and discarding the skipped rows the way OFFSET does.
     *
     * @return list<TaskGroupModel>
     */
    public function listBatchBefore(string $beforeId, int $limit): array;

    /** @return list<TaskGroupModel> */
    public function listByTaskId(string $taskId): array;

    /**
     * @param list<string> $taskGroupIds
     *
     * @return array<string, TaskStatusCountsModel>
     */
    public function listTaskStatusCountsByIds(array $taskGroupIds): array;

    /**
     * @param list<string> $ids
     *
     * @return list<TaskGroupModel>
     */
    public function listByIds(array $ids): array;

    /**
     * @param list<string> $taskGroupIds
     *
     * @return array<string, TaskGroupMembershipFactsModel>
     */
    public function listMembershipFactsByIds(array $taskGroupIds): array;

    public function delete(TaskGroupModel $taskGroup): void;

    /**
     * Pessimistic row lock FOR UPDATE inside the current transaction: the task
     * group is about to be modified/deleted. Conflicting writers wait until
     * commit/rollback. Missing ids are absent from the result map.
     *
     * @param list<string> $ids
     *
     * @return array<string, TaskGroupModel> map keyed by task group id
     */
    public function lockForUpdateByIds(array $ids): array;

    /**
     * Pessimistic key-share row lock FOR KEY SHARE inside the current
     * transaction: the task group is only referenced; ordinary updates are not
     * blocked, but delete/PK update waits. Missing ids are absent from the
     * result map.
     *
     * @param list<string> $ids
     *
     * @return array<string, TaskGroupModel> map keyed by task group id
     */
    public function lockForKeyShareByIds(array $ids): array;

    public function deleteByOwnerId(string $ownerId): void;

    /**
     * Keyset batch of task groups owned by the user, ordered by id ascending.
     *
     * @return list<TaskGroupModel>
     */
    public function listByOwnerIdBatch(string $ownerId, string $cursor, int $limit): array;
}

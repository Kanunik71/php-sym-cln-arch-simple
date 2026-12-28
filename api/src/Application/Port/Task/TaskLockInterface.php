<?php

declare(strict_types=1);

namespace App\Application\Port\Task;

use App\Application\Model\Task\TaskModel;
use App\Application\Model\Task\TaskUserModel;

/**
 * Pessimistic row locks on tasks and task_users inside the current transaction.
 * Locks and returned models are scoped to the given account and active rows.
 *
 * Only UseCase may depend on this port: Services receive already locked models.
 */
interface TaskLockInterface
{
    /**
     * Locks existing task_users rows of the given tasks FOR KEY SHARE (blocks
     * their deletion until commit) and returns the membership snapshot.
     *
     * @param list<string> $taskIds
     *
     * @return array<string, list<TaskUserModel>> map keyed by task id; an open task maps to an empty list
     */
    public function lockUsersForKeyShareByTaskIds(array $taskIds, string $accountId): array;

    /**
     * Pessimistic row lock FOR UPDATE inside the current transaction: the task
     * is about to be modified/deleted or its membership is checked/changed.
     * Conflicting writers wait until commit/rollback. Missing ids are absent
     * from the result map.
     *
     * @param list<string> $ids
     *
     * @return array<string, TaskModel> map keyed by task id
     */
    public function lockForUpdateByIds(array $ids, string $accountId): array;

    /**
     * Pessimistic key-share row lock FOR KEY SHARE inside the current
     * transaction: the task is only referenced; ordinary updates are not
     * blocked, but delete/PK update waits. Missing ids are absent from the
     * result map.
     *
     * @param list<string> $ids
     *
     * @return array<string, TaskModel> map keyed by task id
     */
    public function lockForKeyShareByIds(array $ids, string $accountId): array;
}

<?php

declare(strict_types=1);

namespace App\Application\Port\TaskGroup;

use App\Application\Model\TaskGroup\TaskGroupModel;

/**
 * Pessimistic row locks on the task_groups table inside the current transaction.
 *
 * Only UseCase may depend on this port: Services receive already locked models.
 */
interface TaskGroupLockInterface
{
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
}

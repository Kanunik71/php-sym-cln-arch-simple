<?php

declare(strict_types=1);

namespace App\Application\Port\Task;

use App\Application\Enum\Task\TaskStatusEnum;
use App\Application\Model\Common\PaginationModel;
use App\Application\Model\Task\Read\TaskPageModel;
use App\Application\Model\Task\Read\TaskViewModel;
use App\Application\Model\Task\TaskModel;
use App\Application\Model\Task\TaskUserModel;

interface TaskRepositoryInterface
{
    /**
     * @param list<TaskUserModel>|null $users null = leave existing task_users unchanged
     */
    public function save(TaskModel $task, ?array $users = null): TaskModel;

    public function findById(string $id): ?TaskModel;

    public function findView(string $id): ?TaskViewModel;

    /**
     * @param list<string> $ids
     *
     * @return list<TaskModel>
     */
    public function listByIds(array $ids): array;

    public function listViewPageByUserId(string $userId, PaginationModel $pagination): TaskPageModel;

    /** @return list<TaskModel> */
    public function listByUserId(string $userId): array;

    /** @return list<TaskModel> */
    public function listByOwnerId(string $ownerId): array;

    /**
     * Keyset batch of ids of tasks owned by the user, ordered by id ascending.
     *
     * @return list<string>
     */
    public function listOwnedTaskIdsBatch(string $ownerId, string $cursor, int $limit): array;

    /**
     * Keyset batch of ids of tasks where the user is a participant, ordered by id ascending.
     *
     * @return list<string>
     */
    public function listParticipantTaskIdsBatch(string $userId, string $cursor, int $limit): array;

    /** @return list<TaskUserModel> */
    public function listUsers(string $taskId): array;

    /**
     * @param list<string> $taskIds
     *
     * @return array<string, list<TaskUserModel>> map keyed by task id; an open task maps to an empty list
     */
    public function listUsersByTaskIds(array $taskIds): array;

    /**
     * @param list<string> $ids
     *
     * @return array<string, TaskStatusEnum>
     */
    public function listStatusesByIds(array $ids): array;

    public function delete(TaskModel $task): void;

    /**
     * Deletes all task_users rows of the task in one statement.
     * Explicit replacement for the removed ownership cascade.
     */
    public function deleteUsersByTaskId(string $taskId): void;

    /**
     * Clears parent_id of every direct child of the task in one statement.
     * Explicit replacement for the removed ON DELETE SET NULL constraint.
     */
    public function clearChildrenParentId(string $taskId): void;

    /**
     * Deletes one batch of task_users rows whose task row is missing.
     */
    public function deleteOrphanedTaskUsersBatch(int $limit): int;

    /**
     * Clears parent_id of one batch of tasks whose parent task row is missing.
     */
    public function clearOrphanedTaskParentsBatch(int $limit): int;
}
